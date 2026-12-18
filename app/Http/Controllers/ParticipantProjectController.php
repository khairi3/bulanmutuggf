<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CharterVersion;
use App\Models\Employee;
use App\Models\Event;
use App\Models\Feedback;
use App\Models\Notification;
use App\Models\Phase;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\Stream;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\RegistrationCodeService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ParticipantProjectController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected RegistrationCodeService $codeService
    ) {}

    /**
     * Display Participant Dashboard ("Project Saya" - PAR-07).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $employee = $user->employee;

        $projects = [];
        if ($employee) {
            $projects = Project::with([
                'stream',
                'leader',
                'categories.dimension',
                'currentVersion',
                'teamMembers.employee',
            ])
                ->where(function ($q) use ($employee) {
                    $q->where('leader_employee_id', $employee->id)
                        ->orWhereHas('teamMembers', fn ($tm) => $tm->where('employee_id', $employee->id));
                })
                ->latest()
                ->get();
        }

        $activeEvent = Event::active();
        $hasOpenRegistration = false;
        if ($activeEvent) {
            $activeStreams = $activeEvent->streams()->with('phases')->where('is_active', true)->get();
            $hasOpenRegistration = $activeStreams->contains(fn (Stream $s) => $s->isPhaseOpen(Phase::REGISTRATION));
        }

        return Inertia::render('Participant/Dashboard', [
            'projects' => $projects,
            'activeEvent' => $activeEvent,
            'hasOpenRegistration' => $hasOpenRegistration,
        ]);
    }

    /**
     * Show 6-step registration wizard (PAR-01).
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $activeEvent = Event::active();
        if (! $activeEvent) {
            return redirect()->route('participant.dashboard')
                ->with('error', 'Tidak ada event Bulan Mutu yang sedang aktif.');
        }

        $streams = $activeEvent->streams()
            ->with(['categoryDimensions.options', 'phases'])
            ->where('is_active', true)
            ->get()
            ->map(function (Stream $s) {
                $phase = $s->phase(Phase::REGISTRATION);
                $isOpen = $s->isPhaseOpen(Phase::REGISTRATION);
                $closedReason = null;

                if (! $isOpen) {
                    if (! $phase) {
                        $closedReason = 'Jadwal pendaftaran belum diatur';
                    } elseif ($phase->is_locked) {
                        $closedReason = 'Pendaftaran dikunci oleh panitia';
                    } elseif ($phase->start_at && $phase->start_at > now()) {
                        $closedReason = 'Dibuka pada '.$phase->start_at->format('d M Y H:i');
                    } elseif ($phase->end_at && $phase->end_at < now()) {
                        $closedReason = 'Ditutup pada '.$phase->end_at->format('d M Y H:i');
                    } else {
                        $closedReason = 'Pendaftaran sedang ditutup';
                    }
                }

                $s->setAttribute('is_registration_open', $isOpen);
                $s->setAttribute('registration_closed_reason', $closedReason);

                return $s;
            });

        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        if (! $isAdmin && ! $streams->contains(fn (Stream $s) => (bool) $s->getAttribute('is_registration_open'))) {
            return redirect()->route('participant.dashboard')
                ->with('warning', 'Periode pendaftaran untuk seluruh stream saat ini sedang ditutup. Anda hanya dapat membuka dan merevisi project yang sudah disubmit.');
        }

        $draftProject = null;
        $draftId = $request->query('draft_id');
        if ($draftId) {
            $draftProject = Project::with([
                'categories',
                'currentVersion',
                'teamMembers.employee',
                'files',
            ])->where('id', $draftId)
                ->where('status', Project::STATUS_DRAFT)
                ->first();

            if ($draftProject && $user->employee_id && ! $draftProject->isMember($user->employee_id)) {
                $draftProject = null;
            }

            if ($draftProject && ! $isAdmin) {
                $draftStream = $streams->firstWhere('id', $draftProject->stream_id);
                if (! $draftStream || ! $draftStream->getAttribute('is_registration_open')) {
                    return redirect()->route('participant.dashboard')
                        ->with('error', 'Pendaftaran untuk stream draft project ini sudah ditutup oleh panitia sehingga tidak dapat dilanjutkan/disubmit.');
                }
            }
        }

        return Inertia::render('Participant/Projects/RegisterWizard', [
            'activeEvent' => $activeEvent,
            'streams' => $streams,
            'currentEmployee' => $user->employee,
            'draftProject' => $draftProject,
        ]);
    }

    /**
     * Autosave draft project (PAR-02).
     */
    public function storeDraft(Request $request): JsonResponse
    {
        $user = $request->user();
        $leaderEmployeeId = $user->employee_id;

        if (! $leaderEmployeeId) {
            return response()->json(['success' => false, 'message' => 'Profil karyawan tidak ditemukan.'], 422);
        }

        $projectId = $request->input('project_id');
        $streamId = $request->input('stream_id');
        $title = $request->input('title') ?: 'Draft Project BMG';

        if (! $streamId) {
            return response()->json(['success' => false, 'message' => 'Pilih stream terlebih dahulu.'], 422);
        }

        $stream = Stream::find($streamId);
        if (! $stream || (! $user->hasRole('admin') && ! $stream->isPhaseOpen(Phase::REGISTRATION))) {
            return response()->json([
                'success' => false,
                'message' => 'Pendaftaran untuk stream ini sedang ditutup oleh panitia.',
            ], 403);
        }

        $project = DB::transaction(function () use ($projectId, $streamId, $leaderEmployeeId, $title, $request, $user) {
            $project = $projectId ? Project::find($projectId) : null;

            if (! $project) {
                $project = Project::create([
                    'stream_id' => $streamId,
                    'title' => $title,
                    'status' => Project::STATUS_DRAFT,
                    'leader_employee_id' => $leaderEmployeeId,
                ]);

                // Attach leader as team member
                TeamMember::firstOrCreate([
                    'project_id' => $project->id,
                    'employee_id' => $leaderEmployeeId,
                ], [
                    'member_role' => 'leader',
                    'can_edit' => true,
                ]);
            } else {
                $project->update([
                    'stream_id' => $streamId,
                    'title' => $title,
                ]);
            }

            // Sync categories if provided
            if ($request->has('category_option_ids')) {
                $project->categories()->sync($request->input('category_option_ids'));
            }

            // Sync additional team members if provided
            if ($request->has('member_employee_ids')) {
                $memberIds = array_unique((array) $request->input('member_employee_ids'));
                // Keep leader
                TeamMember::where('project_id', $project->id)
                    ->where('member_role', '!=', 'leader')
                    ->whereNotIn('employee_id', $memberIds)
                    ->delete();

                foreach ($memberIds as $mId) {
                    if ($mId != $leaderEmployeeId) {
                        TeamMember::firstOrCreate([
                            'project_id' => $project->id,
                            'employee_id' => $mId,
                        ], [
                            'member_role' => 'member',
                            'can_edit' => false,
                        ]);
                    }
                }
            }

            // Save draft charter version (v1 or update draft)
            $charterData = [
                'title' => $title,
                'executive_summary' => $request->input('executive_summary'),
                'problem_statement' => $request->input('problem_statement'),
                'goal_statement' => $request->input('goal_statement'),
                'milestones' => $request->input('milestones', []),
                'initiatives' => $request->input('initiatives', []),
                'results' => $request->input('results', []),
                'change_note' => 'Autosave Draft',
                'created_by' => $user->id,
            ];

            $version = CharterVersion::updateOrCreate(
                ['project_id' => $project->id, 'version_no' => 1],
                $charterData
            );

            $project->update(['current_version_id' => $version->id]);

            return $project;
        });

        return response()->json([
            'success' => true,
            'project_id' => $project->id,
            'saved_at' => now()->format('H:i:s'),
        ]);
    }

    /**
     * Submit project registration and generate registration code (PAR-03 & NOT-01).
     */
    public function submit(Request $request): RedirectResponse
    {
        $user = $request->user();
        $leaderEmployee = $user->employee;

        if (! $leaderEmployee) {
            abort(403, 'Hanya karyawan terdaftar yang dapat mendaftar.');
        }

        $streamId = $request->input('stream_id');
        $stream = Stream::with('categoryDimensions')->findOrFail($streamId);

        // Enforce Registration Phase (CFG-03): tolak submit baru jika fase registrasi dikunci / di luar jadwal
        if (! $user->hasRole('admin') && ! $stream->isPhaseOpen(Phase::REGISTRATION)) {
            throw ValidationException::withMessages([
                'stream_id' => "Pendaftaran untuk stream {$stream->name} saat ini sedang ditutup/dikunci oleh panitia. Anda hanya dapat merevisi project yang sudah disubmit.",
            ]);
        }

        // Normalisasi newline (\r\n -> \n) agar hitungan panjang teks konsisten antara browser & server
        $request->merge([
            'title' => is_string($request->input('title')) ? str_replace("\r\n", "\n", trim($request->input('title'))) : $request->input('title'),
            'executive_summary' => is_string($request->input('executive_summary')) ? str_replace("\r\n", "\n", $request->input('executive_summary')) : $request->input('executive_summary'),
            'problem_statement' => is_string($request->input('problem_statement')) ? str_replace("\r\n", "\n", $request->input('problem_statement')) : $request->input('problem_statement'),
            'goal_statement' => is_string($request->input('goal_statement')) ? str_replace("\r\n", "\n", $request->input('goal_statement')) : $request->input('goal_statement'),
        ]);

        $rules = [
            'stream_id' => ['required', 'exists:streams,id'],
            'title' => ['required', 'string', 'max:250'],
            'agree_originality' => ['accepted'],
        ];

        $messages = [
            'agree_originality.accepted' => 'Anda wajib mencentang pernyataan orisinalitas karya.',
            'title.required' => 'Judul project wajib diisi.',
            'title.max' => 'Judul project maksimal 250 karakter.',
            'executive_summary.required' => 'Executive Summary wajib diisi.',
            'executive_summary.max' => 'Executive Summary maksimal 3.000 karakter.',
            'problem_statement.required' => 'Problem Statement wajib diisi.',
            'problem_statement.max' => 'Problem Statement maksimal 3.000 karakter.',
            'goal_statement.required' => 'Goal Statement wajib diisi.',
            'goal_statement.max' => 'Goal Statement maksimal 2.000 karakter.',
        ];

        // Conditional validation based on stream wizard settings
        if ($stream->enable_charter) {
            $rules['executive_summary'] = ['required', 'string', 'max:3000'];
            $rules['problem_statement'] = ['required', 'string', 'max:3000'];
            $rules['goal_statement'] = ['required', 'string', 'max:2000'];
            $rules['milestones'] = ['required', 'array', 'min:1'];
            $rules['milestones.*.milestone'] = ['required', 'string'];
            $rules['initiatives'] = ['required', 'array', 'min:1'];
            $rules['initiatives.*.initiative'] = ['required', 'string'];

            $messages['milestones.min'] = 'Key Milestone wajib diisi minimal 1 baris.';
            $messages['milestones.*.milestone.required'] = 'Nama tahapan pada Key Milestones tidak boleh kosong.';
            $messages['initiatives.min'] = 'Inisiatif perbaikan wajib diisi minimal 1 item.';
            $messages['initiatives.*.initiative.required'] = 'Nama inisiatif perbaikan tidak boleh kosong.';
        } else {
            $rules['executive_summary'] = ['nullable', 'string', 'max:3000'];
            $rules['problem_statement'] = ['nullable', 'string', 'max:3000'];
            $rules['goal_statement'] = ['nullable', 'string', 'max:2000'];
            $rules['milestones'] = ['nullable', 'array'];
            $rules['initiatives'] = ['nullable', 'array'];
        }

        if ($stream->enable_categories && $stream->categoryDimensions->isNotEmpty()) {
            $rules['category_option_ids'] = ['required', 'array', 'min:1'];
            $rules['category_option_ids.*'] = ['exists:category_options,id'];
            $messages['category_option_ids.required'] = 'Pilihan kategori stream wajib dilengkapi.';
        } else {
            $rules['category_option_ids'] = ['nullable', 'array'];
        }

        if ($stream->enable_team) {
            $rules['member_employee_ids'] = ['array'];
            $rules['member_employee_ids.*'] = ['exists:employees,id'];
        } else {
            $rules['member_employee_ids'] = ['nullable', 'array'];
        }

        $rules['external_url'] = ['nullable', 'url', 'max:500'];
        $rules['files'] = ['nullable', 'array'];
        $rules['files.*'] = ['file', 'mimes:pdf,ppt,pptx,xls,xlsx,jpg,jpeg,png,mp4', 'max:102400'];

        $messages['external_url.url'] = 'Format tautan video tidak valid.';
        $messages['files.*.max'] = 'Ukuran berkas maksimal adalah 100 MB.';
        $messages['files.*.mimes'] = 'Format berkas harus berupa PPT, PPTX, PDF, XLS, XLSX, JPG, PNG, atau MP4.';

        $request->validate($rules, $messages);

        // Validate Team Size (CFG-06)
        $allTeamIds = [$leaderEmployee->id];
        if ($stream->enable_team) {
            $memberIds = array_unique((array) $request->input('member_employee_ids', []));
            $allTeamIds = array_unique(array_merge([$leaderEmployee->id], $memberIds));
            $teamCount = count($allTeamIds);

            if ($teamCount < $stream->team_min || $teamCount > $stream->team_max) {
                throw ValidationException::withMessages([
                    'member_employee_ids' => "Jumlah anggota tim untuk stream {$stream->name} harus antara {$stream->team_min} sampai {$stream->team_max} orang (saat ini {$teamCount} orang).",
                ]);
            }
        }

        // Validate max projects per employee in this stream
        foreach ($allTeamIds as $empId) {
            $existingCount = Project::where('stream_id', $stream->id)
                ->where('status', '!=', Project::STATUS_DRAFT)
                ->where(function ($q) use ($empId) {
                    $q->where('leader_employee_id', $empId)
                        ->orWhereHas('teamMembers', fn ($tm) => $tm->where('employee_id', $empId));
                })
                ->count();

            if ($existingCount >= $stream->max_projects_per_employee) {
                $emp = Employee::find($empId);
                throw ValidationException::withMessages([
                    'member_employee_ids' => "Karyawan {$emp->full_name} ({$emp->employee_index}) telah mencapai batas maksimal ({$stream->max_projects_per_employee}) project di stream ini.",
                ]);
            }
        }

        // Submit transaction with row locking code generation
        $project = DB::transaction(function () use ($request, $stream, $leaderEmployee, $allTeamIds, $user) {
            $projectId = $request->input('project_id');
            $project = $projectId ? Project::find($projectId) : null;

            if (! $project) {
                $project = Project::create([
                    'stream_id' => $stream->id,
                    'title' => $request->input('title'),
                    'leader_employee_id' => $leaderEmployee->id,
                    'status' => Project::STATUS_DRAFT,
                ]);
            }

            // Generate Unique Registration Code (PAR-03)
            $categoryOptionIds = (array) $request->input('category_option_ids', []);
            $regCode = $this->codeService->generateCode($stream, $categoryOptionIds);

            $project->update([
                'title' => $request->input('title'),
                'stream_id' => $stream->id,
                'registration_code' => $regCode,
                'status' => Project::STATUS_SUBMITTED,
                'submitted_at' => now(),
            ]);

            // Sync categories
            $project->categories()->sync($categoryOptionIds);

            // Sync team members
            $project->teamMembers()->delete();
            foreach ($allTeamIds as $empId) {
                $isLeader = ($empId === $leaderEmployee->id);
                TeamMember::create([
                    'project_id' => $project->id,
                    'employee_id' => $empId,
                    'member_role' => $isLeader ? 'leader' : 'member',
                    'can_edit' => $isLeader,
                ]);
            }

            // Save Snapshot v1 (PAR-06)
            $version = CharterVersion::updateOrCreate(
                ['project_id' => $project->id, 'version_no' => 1],
                [
                    'title' => $project->title,
                    'executive_summary' => $request->input('executive_summary'),
                    'problem_statement' => $request->input('problem_statement'),
                    'goal_statement' => $request->input('goal_statement'),
                    'milestones' => $request->input('milestones', []),
                    'initiatives' => $request->input('initiatives', []),
                    'results' => $request->input('results', []),
                    'change_note' => 'Pengajuan Pertama (Initial Submission)',
                    'created_by' => $user->id,
                    'created_at' => now(),
                ]
            );

            $project->update(['current_version_id' => $version->id]);

            // Save external video link if provided (PAR-05)
            if ($request->filled('external_url')) {
                $project->files()->create([
                    'charter_version_id' => $version->id,
                    'file_category' => 'final_video',
                    'external_url' => $request->input('external_url'),
                    'original_name' => 'Tautan Video Implementasi',
                    'uploaded_by' => $user->id,
                ]);
            }

            // Save uploaded supporting files if provided (PAR-04)
            if ($request->hasFile('files')) {
                $files = $request->file('files');
                if (! is_array($files)) {
                    $files = [$files];
                }
                $eventId = $stream->event_id ?? 'default';

                foreach ($files as $uploadedFile) {
                    if (! $uploadedFile) {
                        continue;
                    }
                    $ext = $uploadedFile->getClientOriginalExtension();
                    $uuid = Str::uuid()->toString();
                    $storageDir = "private/events/{$eventId}/projects/{$project->id}";
                    $path = $uploadedFile->storeAs($storageDir, "{$uuid}.{$ext}");

                    $project->files()->create([
                        'charter_version_id' => $version->id,
                        'file_category' => 'supporting',
                        'storage_path' => $path,
                        'original_name' => $uploadedFile->getClientOriginalName(),
                        'mime_type' => $uploadedFile->getMimeType(),
                        'size_bytes' => $uploadedFile->getSize(),
                        'uploaded_by' => $user->id,
                    ]);
                }
            }

            // Notifications for all members (NOT-01)
            $usersToNotify = User::whereIn('employee_id', $allTeamIds)->get();
            foreach ($usersToNotify as $u) {
                Notification::send(
                    userId: $u->id,
                    type: 'project_submitted',
                    title: Str::limit("Registrasi Berhasil: {$project->title}", 195),
                    message: "Project tim Anda berhasil diajukan dengan Kode Registrasi: {$regCode}.",
                    link: "/participant/projects/{$project->id}"
                );
            }

            AuditLog::log(
                action: 'SUBMIT_PROJECT',
                entityType: 'Project',
                entityId: $project->id,
                after: ['registration_code' => $regCode, 'status' => Project::STATUS_SUBMITTED],
                reason: "Pengajuan registrasi project berhasil terbit kode: {$regCode}"
            );

            return $project;
        });

        return redirect()->route('participant.projects.show', $project->id)
            ->with('success', "Selamat! Project Anda berhasil diajukan dengan Kode Registrasi: {$project->registration_code}");
    }

    /**
     * Show project detail and charter versions.
     */
    public function show(Project $project): Response
    {
        $this->authorize('view', $project);

        $project->load([
            'stream',
            'leader',
            'categories.dimension',
            'currentVersion',
            'versions.creator.employee',
            'teamMembers.employee',
            'files.uploader.employee',
            'feedbacks' => fn ($q) => $q->where('status', Feedback::STATUS_SENT)
                ->whereNull('parent_id')
                ->with(['author.employee', 'replies.author.employee'])
                ->latest('created_at'),
        ]);

        return Inertia::render('Participant/Projects/Show', [
            'project' => $project,
        ]);
    }

    /**
     * Mark verifier feedback as read by participant (VER-05, PAR-08).
     */
    public function markFeedbackRead(Request $request, Feedback $feedback): mixed
    {
        $project = $feedback->project;
        $this->authorize('feedback', $project);

        if (! $feedback->read_at) {
            $feedback->update(['read_at' => now()]);
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Catatan feedback ditandai sudah dibaca.');
    }

    /**
     * Balas catatan feedback (thread) oleh peserta (PAR-09).
     */
    public function replyFeedback(Request $request, Feedback $feedback): RedirectResponse
    {
        $project = $feedback->project;
        $this->authorize('feedback', $project);

        $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], [
            'body.required' => 'Isi balasan feedback tidak boleh kosong.',
            'body.max' => 'Isi balasan maksimal 2.000 karakter.',
        ]);

        $parentId = $feedback->parent_id ?: $feedback->id;

        $project->feedbacks()->create([
            'parent_id' => $parentId,
            'author_user_id' => $request->user()->id,
            'charter_section' => $feedback->charter_section,
            'body' => $request->input('body'),
            'status' => Feedback::STATUS_SENT,
            'sent_at' => now(),
        ]);

        // Kirim notifikasi ke verifikator pembuat catatan
        if ($feedback->author_user_id && $feedback->author_user_id !== $request->user()->id) {
            $senderName = $request->user()->employee?->full_name ?? $request->user()->name;
            Notification::send(
                userId: $feedback->author_user_id,
                type: 'feedback_reply',
                title: "Balasan Catatan ({$project->registration_code})",
                message: "{$senderName} membalas catatan verifikasi pada project {$project->registration_code}.",
                link: "/verifier/projects/{$project->id}"
            );
        }

        return back()->with('success', 'Balasan feedback berhasil dikirim.');
    }

    /**
     * Tandai catatan feedback sudah ditindaklanjuti (PAR-09).
     */
    public function resolveFeedback(Request $request, Feedback $feedback): RedirectResponse
    {
        $project = $feedback->project;
        $this->authorize('feedback', $project);

        $newResolved = ! $feedback->is_resolved;

        $feedback->update([
            'is_resolved' => $newResolved,
            'resolved_at' => $newResolved ? now() : null,
            'resolved_by' => $newResolved ? $request->user()->id : null,
        ]);

        // Kirim notifikasi ke verifikator pembuat catatan
        if ($newResolved && $feedback->author_user_id && $feedback->author_user_id !== $request->user()->id) {
            $senderName = $request->user()->employee?->full_name ?? $request->user()->name;
            Notification::send(
                userId: $feedback->author_user_id,
                type: 'feedback_resolved',
                title: "Catatan Ditindaklanjuti ({$project->registration_code})",
                message: "{$senderName} menandai catatan verifikasi pada project {$project->registration_code} telah ditindaklanjuti.",
                link: "/verifier/projects/{$project->id}"
            );
        }

        $statusMsg = $newResolved ? 'ditandai sudah ditindaklanjuti' : 'dibatalkan status tindak lanjutnya';

        return back()->with('success', "Catatan feedback berhasil {$statusMsg}.");
    }

    /**
     * Update project charter snapshot (v1 -> v2 versioning) (PAR-06).
     */
    public function updateCharter(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $request->merge([
            'title' => is_string($request->input('title')) ? str_replace("\r\n", "\n", trim($request->input('title'))) : $request->input('title'),
            'executive_summary' => is_string($request->input('executive_summary')) ? str_replace("\r\n", "\n", $request->input('executive_summary')) : $request->input('executive_summary'),
            'problem_statement' => is_string($request->input('problem_statement')) ? str_replace("\r\n", "\n", $request->input('problem_statement')) : $request->input('problem_statement'),
            'goal_statement' => is_string($request->input('goal_statement')) ? str_replace("\r\n", "\n", $request->input('goal_statement')) : $request->input('goal_statement'),
        ]);

        $charterEnabled = (bool) ($project->stream?->enable_charter ?? true);

        $request->validate([
            'title' => ['required', 'string', 'max:250'],
            'executive_summary' => [$charterEnabled ? 'required' : 'nullable', 'string', 'max:3000'],
            'problem_statement' => [$charterEnabled ? 'required' : 'nullable', 'string', 'max:3000'],
            'goal_statement' => [$charterEnabled ? 'required' : 'nullable', 'string', 'max:2000'],
            'change_note' => ['required', 'string', 'max:255'],
            'milestones' => [$charterEnabled ? 'required' : 'nullable', 'array', ...($charterEnabled ? ['min:1'] : [])],
            'milestones.*.milestone' => ['required', 'string', 'max:255'],
            'milestones.*.target_date' => ['nullable', 'string', 'max:50'],
            'milestones.*.pic' => ['nullable', 'string', 'max:150'],
            'milestones.*.status' => ['nullable', 'string', 'in:Plan,In Progress,Done'],
            'initiatives' => [$charterEnabled ? 'required' : 'nullable', 'array', ...($charterEnabled ? ['min:1'] : [])],
            'results' => ['nullable', 'array'],
        ], [
            'title.max' => 'Judul project maksimal 250 karakter.',
            'executive_summary.max' => 'Executive Summary maksimal 3.000 karakter.',
            'problem_statement.max' => 'Problem Statement maksimal 3.000 karakter.',
            'goal_statement.max' => 'Goal Statement maksimal 2.000 karakter.',
            'change_note.required' => 'Catatan perubahan wajib diisi untuk riwayat versi charter.',
            'milestones.min' => 'Key Milestones wajib memiliki minimal 1 tahapan.',
            'milestones.*.milestone.required' => 'Nama tahapan pada Key Milestones tidak boleh kosong.',
        ]);

        $user = $request->user();

        DB::transaction(function () use ($project, $request, $user) {
            $nextVersion = ($project->versions()->max('version_no') ?: 1) + 1;

            $version = CharterVersion::create([
                'project_id' => $project->id,
                'version_no' => $nextVersion,
                'title' => $request->input('title'),
                'executive_summary' => $request->input('executive_summary'),
                'problem_statement' => $request->input('problem_statement'),
                'goal_statement' => $request->input('goal_statement'),
                'milestones' => $request->input('milestones', []),
                'initiatives' => $request->input('initiatives', []),
                'results' => $request->input('results', []),
                'change_note' => $request->input('change_note'),
                'created_by' => $user->id,
                'created_at' => now(),
            ]);

            $project->update([
                'title' => $request->input('title'),
                'current_version_id' => $version->id,
            ]);

            AuditLog::log(
                action: 'UPDATE_CHARTER_VERSION',
                entityType: 'Project',
                entityId: $project->id,
                after: ['version_no' => $nextVersion, 'change_note' => $request->input('change_note')],
                reason: "Pembaruan charter versi {$nextVersion}: {$request->input('change_note')}"
            );
        });

        return back()->with('success', 'Project Charter berhasil diperbarui ke versi baru!');
    }

    /**
     * Update team members and/or transfer project leadership by current leader.
     */
    public function updateTeam(Request $request, Project $project): RedirectResponse
    {
        $user = $request->user();

        if ($project->leader_employee_id !== $user->employee_id && ! $user->hasRole('admin')) {
            abort(403, 'Hanya Ketua Tim yang dapat mengubah susunan anggota atau mengganti ketua project.');
        }

        if ($project->is_locked || in_array($project->status, Project::CONVENTION_STATUSES, true)) {
            return back()->with('error', 'Susunan tim tidak dapat diubah karena project sudah difinalisasi atau terkunci.');
        }

        $validated = $request->validate([
            'leader_employee_id' => ['required', 'integer', 'exists:employees,id'],
            'member_employee_ids' => ['required', 'array', 'min:1'],
            'member_employee_ids.*' => ['integer', 'exists:employees,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'leader_employee_id.required' => 'Ketua tim wajib dipilih.',
            'member_employee_ids.required' => 'Daftar anggota tim tidak boleh kosong.',
            'reason.required' => 'Alasan perubahan susunan tim wajib diisi.',
            'reason.min' => 'Alasan perubahan minimal 5 karakter.',
            'reason.max' => 'Alasan perubahan maksimal 500 karakter.',
        ]);

        $newLeaderId = (int) $validated['leader_employee_id'];
        $newMemberIds = collect($validated['member_employee_ids'])
            ->map(fn ($id) => (int) $id)
            ->push($newLeaderId)
            ->unique()
            ->values();

        $stream = $project->stream;
        $teamCount = $newMemberIds->count();

        if ($stream && $stream->enable_team) {
            if ($teamCount < $stream->team_min || $teamCount > $stream->team_max) {
                throw ValidationException::withMessages([
                    'member_employee_ids' => "Jumlah anggota tim untuk stream {$stream->name} harus antara {$stream->team_min} sampai {$stream->team_max} orang (saat ini {$teamCount} orang).",
                ]);
            }
        }

        // Validasi kuota maksimal project per karyawan untuk anggota baru
        $oldLeaderId = (int) $project->leader_employee_id;
        $oldMemberIds = $project->teamMembers()->pluck('employee_id')->map(fn ($id) => (int) $id);
        $addedIds = $newMemberIds->diff($oldMemberIds)->values();
        $removedIds = $oldMemberIds->diff($newMemberIds)->values();

        if ($stream && $stream->max_projects_per_employee > 0) {
            foreach ($addedIds as $empId) {
                $existingCount = Project::where('stream_id', $stream->id)
                    ->where('id', '!=', $project->id)
                    ->where('status', '!=', Project::STATUS_DRAFT)
                    ->where(function ($q) use ($empId) {
                        $q->where('leader_employee_id', $empId)
                            ->orWhereHas('teamMembers', fn ($tm) => $tm->where('employee_id', $empId));
                    })
                    ->count();

                if ($existingCount >= $stream->max_projects_per_employee) {
                    $emp = Employee::find($empId);
                    throw ValidationException::withMessages([
                        'member_employee_ids' => "Karyawan {$emp?->full_name} ({$emp?->employee_index}) telah mencapai batas maksimal ({$stream->max_projects_per_employee}) project di stream ini.",
                    ]);
                }
            }
        }

        $reason = trim($validated['reason']);
        $leaderChanged = $newLeaderId !== $oldLeaderId;
        $actorName = $user->employee?->full_name ?? $user->name ?? 'Ketua Tim';
        $regCode = $project->registration_code ?? ('Project #'.$project->id);

        DB::transaction(function () use (
            $project,
            $oldLeaderId,
            $newLeaderId,
            $oldMemberIds,
            $newMemberIds,
            $addedIds,
            $removedIds,
            $reason,
            $leaderChanged,
            $actorName,
            $regCode
        ) {
            // Update ketua pada project
            if ($leaderChanged) {
                $project->update(['leader_employee_id' => $newLeaderId]);
            }

            // Sinkronisasi ulang daftar anggota tim
            $project->teamMembers()->delete();
            foreach ($newMemberIds as $empId) {
                $isLeader = $empId === $newLeaderId;
                TeamMember::create([
                    'project_id' => $project->id,
                    'employee_id' => $empId,
                    'member_role' => $isLeader ? 'leader' : 'member',
                    'can_edit' => $isLeader,
                ]);
            }

            // Audit Log
            AuditLog::log(
                action: $leaderChanged ? 'TRANSFER_PROJECT_LEADER' : 'UPDATE_TEAM_MEMBERS',
                entityType: 'Project',
                entityId: $project->id,
                before: [
                    'leader_employee_id' => $oldLeaderId,
                    'member_employee_ids' => $oldMemberIds->all(),
                ],
                after: [
                    'leader_employee_id' => $newLeaderId,
                    'member_employee_ids' => $newMemberIds->all(),
                ],
                reason: "Perubahan tim oleh {$actorName}: {$reason}"
            );

            // Notifikasi ke ketua baru jika terjadi serah terima ketua
            if ($leaderChanged) {
                $newLeaderUser = User::where('employee_id', $newLeaderId)->first();
                if ($newLeaderUser) {
                    Notification::send(
                        userId: $newLeaderUser->id,
                        type: 'team_leader_changed',
                        title: "Anda Ditunjuk Sebagai Ketua Tim ({$regCode})",
                        message: "{$actorName} menyerahkan jabatan Ketua Tim project '{$project->title}' ({$regCode}) kepada Anda. Alasan: {$reason}",
                        link: "/participant/projects/{$project->id}"
                    );
                }
            }

            // Notifikasi ke anggota baru yang ditambahkan
            $addedUsers = User::whereIn('employee_id', $addedIds->reject(fn ($id) => $id === $newLeaderId && $leaderChanged))->get();
            foreach ($addedUsers as $u) {
                Notification::send(
                    userId: $u->id,
                    type: 'team_member_added',
                    title: "Ditambahkan ke Tim Project ({$regCode})",
                    message: "{$actorName} menambahkan Anda sebagai anggota tim pada project '{$project->title}' ({$regCode}). Alasan: {$reason}",
                    link: "/participant/projects/{$project->id}"
                );
            }

            // Notifikasi ke anggota yang dikeluarkan (kecuali pelaku sendiri)
            $removedUsers = User::whereIn('employee_id', $removedIds)->get();
            foreach ($removedUsers as $u) {
                if ($u->employee_id === auth()->user()?->employee_id) {
                    continue;
                }
                Notification::send(
                    userId: $u->id,
                    type: 'team_member_removed',
                    title: "Perubahan Susunan Tim ({$regCode})",
                    message: "Anda telah dikeluarkan dari susunan tim project '{$project->title}' ({$regCode}) oleh {$actorName}. Alasan: {$reason}",
                    link: null
                );
            }
        });

        // Jika ketua lama memilih keluar dari tim sekalian, arahkan kembali ke dashboard peserta
        $actorStillInTeam = $user->employee_id && $newMemberIds->contains((int) $user->employee_id);
        if (! $actorStillInTeam && ! $user->hasRole('admin')) {
            return redirect()->route('participant.dashboard')
                ->with('success', "Jabatan Ketua Tim {$regCode} berhasil diserahkan dan Anda telah keluar dari tim.");
        }

        $msg = $leaderChanged
            ? 'Susunan tim & pergantian Ketua Project berhasil disimpan.'
            : 'Susunan anggota tim berhasil diperbarui.';

        return back()->with('success', $msg);
    }

    /**
     * Upload supporting document or video link (PAR-04, PAR-05, 3.7).
     */
    public function uploadFile(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        if ($request->has('external_url') && $request->input('external_url')) {
            $request->validate([
                'external_url' => ['required', 'url', 'max:500'],
                'original_name' => ['required', 'string', 'max:255'],
            ]);

            $project->files()->create([
                'charter_version_id' => $project->current_version_id,
                'file_category' => 'final_video',
                'external_url' => $request->input('external_url'),
                'original_name' => $request->input('original_name'),
                'uploaded_by' => $request->user()->id,
            ]);

            return back()->with('success', 'Tautan video berhasil ditambahkan.');
        }

        $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,ppt,pptx,xls,xlsx,jpg,jpeg,png,mp4',
                'max:102400', // max 100MB for video
            ],
            'file_category' => ['nullable', 'string', 'in:supporting,final_presentation,final_video,visit_photo'],
        ]);

        $uploadedFile = $request->file('file');
        $ext = $uploadedFile->getClientOriginalExtension();
        $uuid = Str::uuid()->toString();
        $eventId = $project->stream?->event_id ?? 'default';

        // PRD 6.3: events/{event_id}/projects/{project_id}/{uuid}.{ext}
        $storageDir = "private/events/{$eventId}/projects/{$project->id}";
        $path = $uploadedFile->storeAs($storageDir, "{$uuid}.{$ext}");

        $category = $request->input('file_category', 'supporting');

        // When uploading a new final presentation or video, mark previous active files as supporting
        if ($category === 'final_presentation') {
            $project->files()->where('file_category', 'final_presentation')->update(['file_category' => 'supporting']);
        } elseif ($category === 'final_video') {
            $project->files()->where('file_category', 'final_video')->update(['file_category' => 'supporting']);
        }

        $project->files()->create([
            'charter_version_id' => $project->current_version_id,
            'file_category' => $category,
            'storage_path' => $path,
            'original_name' => $uploadedFile->getClientOriginalName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size_bytes' => $uploadedFile->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Berkas berhasil diunggah.');
    }

    /**
     * Secure file download via policy (Task 3.7).
     */
    public function downloadFile(Request $request, Project $project, ProjectFile $file): mixed
    {
        $this->authorize('downloadFile', [$project, $file]);

        if ($request->boolean('inline') || $request->has('preview')) {
            return $this->previewFile($request, $project, $file);
        }

        if ($file->external_url) {
            return redirect()->away($file->external_url);
        }

        if (! Storage::exists($file->storage_path)) {
            abort(404, 'Berkas tidak ditemukan di server.');
        }

        return Storage::download($file->storage_path, $file->original_name);
    }

    /**
     * Preview presentation / document / image inline in browser without downloading (Task JUR-03).
     */
    public function previewFile(Request $request, Project $project, ProjectFile $file, ?string $asset = null): mixed
    {
        $this->authorize('downloadFile', [$project, $file]);

        if ($file->external_url) {
            return redirect()->away($file->external_url);
        }

        if (! Storage::exists($file->storage_path)) {
            abort(404, 'Berkas tidak ditemukan di server.');
        }

        $realPath = Storage::path($file->storage_path);
        $extension = strtolower(pathinfo($file->original_name, PATHINFO_EXTENSION));
        $mimeType = $file->mime_type ?: Storage::mimeType($file->storage_path);

        // 1. PDF files: direct inline rendering with native browser PDF viewer
        if ($extension === 'pdf' || $mimeType === 'application/pdf') {
            return response()->file($realPath, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.addslashes($file->original_name).'"',
                'Cache-Control' => 'public, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        // 2. Images and video media: stream inline
        if (str_starts_with($mimeType, 'image/') || str_starts_with($mimeType, 'video/')) {
            return response()->file($realPath, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => 'inline; filename="'.addslashes($file->original_name).'"',
                'Accept-Ranges' => 'bytes',
            ]);
        }

        // 3. PPTX / PPT / Office Presentation files
        if (in_array($extension, ['pptx', 'ppt', 'ppsx', 'odp'])) {
            $cacheDir = storage_path('app/preview_cache/'.$file->id);
            $qlDir = $cacheDir.'/'.pathinfo($realPath, PATHINFO_BASENAME).'.qlpreview';

            // Serve asset inside cached preview (e.g. Attachment1.png)
            if ($asset) {
                $assetPath = $qlDir.'/'.$asset;
                if (file_exists($assetPath)) {
                    $assetMime = match (strtolower(pathinfo($asset, PATHINFO_EXTENSION))) {
                        'png' => 'image/png',
                        'jpg', 'jpeg' => 'image/jpeg',
                        'gif' => 'image/gif',
                        'svg' => 'image/svg+xml',
                        'pdf' => 'application/pdf',
                        default => 'application/octet-stream',
                    };

                    return response()->file($assetPath, [
                        'Content-Type' => $assetMime,
                        'Content-Disposition' => 'inline',
                        'Cache-Control' => 'public, max-age=86400',
                    ]);
                }
                abort(404, 'Asset pratinjau tidak ditemukan.');
            }

            // Generate QuickLook HTML preview if not yet cached (macOS)
            if (! file_exists($qlDir.'/Preview.html')) {
                if (! is_dir($cacheDir)) {
                    mkdir($cacheDir, 0755, true);
                }
                if (file_exists('/usr/bin/qlmanage')) {
                    exec('/usr/bin/qlmanage -p -o '.escapeshellarg($cacheDir).' '.escapeshellarg($realPath).' 2>&1');
                    // Convert vector PDFs to PNG with sips for standard browser compatibility
                    if (is_dir($qlDir) && file_exists('/usr/bin/sips')) {
                        $pdfFiles = glob($qlDir.'/*.pdf') ?: [];
                        foreach ($pdfFiles as $pdf) {
                            $png = substr($pdf, 0, -4).'.png';
                            exec('/usr/bin/sips -s format png '.escapeshellarg($pdf).' --out '.escapeshellarg($png).' > /dev/null 2>&1');
                        }
                    }
                }
            }

            if (file_exists($qlDir.'/Preview.html')) {
                $html = file_get_contents($qlDir.'/Preview.html');

                // Swap PDF images to PNG if converted
                $html = preg_replace_callback('/src="([^"]+)\.pdf"/i', function ($matches) use ($qlDir) {
                    $pngFile = $matches[1].'.png';
                    if (file_exists($qlDir.'/'.$pngFile)) {
                        return 'src="'.$pngFile.'"';
                    }

                    return $matches[0];
                }, $html);

                // Set base URL for relative assets
                $baseUrl = url($request->path());
                if (! str_ends_with($baseUrl, '/')) {
                    $baseUrl .= '/';
                }

                $deckEnhancement = '
                <base href="'.htmlspecialchars($baseUrl).'">
                <style>
                    html, body {
                        background-color: #0b1120 !important;
                        margin: 0;
                        padding: 24px 16px 40px;
                        display: flex;
                        flex-direction: column;
                        align-items: center;
                        gap: 24px;
                        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
                    }
                    div.slide {
                        margin: 0 auto !important;
                        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.6), 0 8px 10px -6px rgba(0, 0, 0, 0.6) !important;
                        border-radius: 10px !important;
                        overflow: hidden !important;
                        background-color: #ffffff !important;
                        transition: transform 0.2s ease, box-shadow 0.2s ease;
                    }
                </style>';

                $html = str_replace('<head>', '<head>'.$deckEnhancement, $html);

                return response($html, 200, [
                    'Content-Type' => 'text/html; charset=utf-8',
                    'Content-Disposition' => 'inline',
                ]);
            }
        }

        // Fallback: serve inline file
        return response()->file($realPath, [
            'Content-Type' => $mimeType ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($file->original_name).'"',
        ]);
    }

    /**
     * Finalise Project: locks all project data before Convention Day (PAR-11).
     */
    public function finaliseProject(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        if ($project->is_locked || $project->status === Project::STATUS_FINALISED) {
            return back()->with('info', 'Project sudah di-finalise sebelumnya dan terkunci.');
        }

        if ($project->status !== Project::STATUS_QUALIFIED) {
            throw ValidationException::withMessages([
                'status' => 'Hanya project yang telah Lolos Seleksi Convention Day yang dapat di-Finalise.',
            ]);
        }

        $request->validate([
            'confirmation_code' => ['required', 'string'],
        ], [
            'confirmation_code.required' => 'Ketikkan kode registrasi project untuk mengonfirmasi penguncian.',
        ]);

        if (trim($request->input('confirmation_code')) !== trim($project->registration_code)) {
            throw ValidationException::withMessages([
                'confirmation_code' => "Kode konfirmasi salah. Harap ketik persis sama dengan kode registrasi: {$project->registration_code}",
            ]);
        }

        // Checklist kelengkapan presentasi (PAR-11)
        $hasPresentation = $project->files()->where('file_category', 'final_presentation')->exists();
        if (! $hasPresentation) {
            throw ValidationException::withMessages([
                'files' => 'Anda wajib mengunggah file Presentasi Final (PDF) sebelum Finalise Project.',
            ]);
        }

        DB::transaction(function () use ($project) {
            $project->update([
                'status' => Project::STATUS_FINALISED,
                'finalised_at' => now(),
                'is_locked' => true,
            ]);

            AuditLog::log(
                action: 'FINALISE_PROJECT',
                entityType: 'Project',
                entityId: $project->id,
                after: ['status' => Project::STATUS_FINALISED, 'finalised_at' => now()],
                reason: "Peserta memfinalisasi materi Convention Day untuk {$project->registration_code}"
            );
        });

        return back()->with('success', "Selamat! Project {$project->registration_code} berhasil di-Finalise dan data telah dikunci untuk penjurian Convention Day.");
    }

    /**
     * Delete a draft or submitted project (e.g. double submit).
     */
    public function destroy(Request $request, Project $project): RedirectResponse
    {
        $user = $request->user();

        // Ensure user is the leader of this project or an admin
        if ($project->leader_employee_id !== $user->employee_id && ! $user->hasRole('admin')) {
            abort(403, 'Hanya ketua tim yang dapat menghapus project ini.');
        }

        // Project yang sudah terkunci di tahap convention tidak boleh dihapus
        if ($project->is_locked || in_array($project->status, Project::CONVENTION_STATUSES, true)) {
            return back()->with('error', 'Project yang sudah masuk tahap Convention Day atau terkunci tidak dapat dihapus.');
        }

        // Project yang sudah dinilai final / diverifikasi oleh verifikator tidak dapat dihapus oleh peserta
        if (in_array($project->status, [Project::STATUS_VERIFIED, Project::STATUS_QUALIFIED, Project::STATUS_UNQUALIFIED], true)
            || $project->scoreSheets()->where('status', 'submitted')->exists()
        ) {
            return back()->with('error', 'Project yang sudah selesai diverifikasi atau dinilai oleh Verifikator tidak dapat dihapus.');
        }

        $isDraft = $project->status === Project::STATUS_DRAFT;

        if (! $isDraft) {
            $request->validate([
                'reason' => ['nullable', 'string', 'max:1000'],
            ]);
        }

        $reason = trim((string) $request->input('reason', '')) ?: ($isDraft ? 'Hapus draft' : 'Double submit / pendaftaran ulang oleh peserta');
        $title = $project->title;
        $regCode = $project->registration_code ?? ('Draft #'.$project->id);
        $leaderName = $user->employee?->full_name ?? $user->name ?? 'Ketua Tim';

        DB::transaction(function () use ($project, $user, $title, $regCode, $reason, $isDraft, $leaderName) {
            if ($isDraft) {
                $project->teamMembers()->delete();
                $project->categories()->detach();
                $project->charterVersions()->delete();
                $project->files()->delete();
                $project->forceDelete();

                AuditLog::log(
                    action: 'DELETE_DRAFT_PROJECT',
                    entityType: 'Project',
                    entityId: $project->id,
                    before: ['title' => $title, 'status' => 'draft'],
                    reason: "Menghapus draft project: {$title}"
                );
            } else {
                // Notifikasi ke anggota tim lainnya jika ada
                $teamUserIds = $project->teamMembers()->with('employee.user')->get()
                    ->pluck('employee.user.id')
                    ->filter(fn ($id) => $id && $id !== $user->id)
                    ->unique();

                foreach ($teamUserIds as $uId) {
                    Notification::send(
                        userId: $uId,
                        type: 'project_deleted',
                        title: "Project Dihapus oleh Ketua Tim ({$regCode})",
                        message: "Project '{$title}' ({$regCode}) telah dihapus oleh Ketua Tim ({$leaderName}) dengan alasan: {$reason}",
                        link: null
                    );
                }

                $project->update([
                    'deletion_reason' => $reason,
                    'deleted_by' => $user->id,
                ]);

                $project->delete();

                AuditLog::log(
                    action: 'DELETE_PROJECT_BY_PARTICIPANT',
                    entityType: 'Project',
                    entityId: $project->id,
                    before: [
                        'title' => $title,
                        'registration_code' => $regCode,
                        'status' => $project->status,
                        'stream_id' => $project->stream_id,
                    ],
                    reason: "Dihapus oleh Peserta ({$leaderName}): {$reason}"
                );
            }
        });

        $msg = $isDraft
            ? "Draft project \"{$title}\" berhasil dihapus."
            : "Project \"{$regCode} - {$title}\" berhasil dihapus.";

        return redirect()->route('participant.dashboard')->with('success', $msg);
    }
}
