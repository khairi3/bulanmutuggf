<?php

namespace Tests\Feature;

use App\Models\CategoryOption;
use App\Models\CharterVersion;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\Stream;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ParticipantProjectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    public function test_participant_can_save_draft_project(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $response = $this->actingAs($leader)->postJson('/participant/projects/draft', [
            'stream_id' => $cic->id,
            'title' => 'Otomasi Sortir Buah Nanas',
            'executive_summary' => 'Ringkasan draft',
            'milestones' => [['milestone' => 'Tahap 1', 'target_date' => '2026-10-01', 'pic' => 'Dedi', 'status' => 'Plan']],
        ]);

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertTrue($data['success']);
        $this->assertNotNull($data['project_id']);

        $this->assertDatabaseHas('projects', [
            'id' => $data['project_id'],
            'title' => 'Otomasi Sortir Buah Nanas',
            'status' => 'draft',
            'registration_code' => null,
        ]);
    }

    public function test_participant_can_submit_project_and_receives_unique_code(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $member1 = Employee::where('employee_index', 'EMP1008')->first();
        $member2 = Employee::where('employee_index', 'EMP1009')->first();
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $bOpt = CategoryOption::where('abbreviation', 'B')->first();
        $mechOpt = CategoryOption::where('abbreviation', 'MECH')->first();
        $pg1Opt = CategoryOption::where('abbreviation', 'PG1')->first();

        $response = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $cic->id,
            'title' => 'Otomasi Mesin Pengering Hasil Panen',
            'executive_summary' => 'Executive summary inovasi mesin pengering',
            'problem_statement' => 'Biaya listrik pengering konvensional sangat tinggi',
            'goal_statement' => 'Menurunkan konsumsi daya listrik 25%',
            'category_option_ids' => [$bOpt->id, $mechOpt->id, $pg1Opt->id],
            'member_employee_ids' => [$member1->id, $member2->id], // 3 total members (meets min 3)
            'milestones' => [
                ['milestone' => 'Analisis Awal', 'target_date' => '2026-10-15', 'pic' => 'Dedi', 'status' => 'Done'],
            ],
            'initiatives' => [
                ['initiative' => 'Modifikasi Sensor Inverter', 'description' => 'Mengatur rpm motor otomatis'],
            ],
            'agree_originality' => true,
        ]);

        $project = Project::where('title', 'Otomasi Mesin Pengering Hasil Panen')->first();
        $this->assertNotNull($project);
        $this->assertEquals('submitted', $project->status);
        $this->assertEquals('BMECHPG1-001', $project->registration_code);
        $this->assertNotNull($project->submitted_at);

        // Assert redirect to show page
        $response->assertRedirect("/participant/projects/{$project->id}");

        // Assert v1 charter snapshot was created
        $this->assertDatabaseHas('charter_versions', [
            'project_id' => $project->id,
            'version_no' => 1,
            'title' => 'Otomasi Mesin Pengering Hasil Panen',
        ]);

        // Assert notifications were created for all team members (Task 3.10)
        $this->assertDatabaseHas('notifications', [
            'user_id' => $leader->id,
            'type' => 'project_submitted',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $member1->user->id,
            'type' => 'project_submitted',
        ]);
    }

    public function test_participant_can_submit_project_with_supporting_files_and_video_url(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $member1 = Employee::where('employee_index', 'EMP1008')->first();
        $member2 = Employee::where('employee_index', 'EMP1009')->first();
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $bOpt = CategoryOption::where('abbreviation', 'B')->first();
        $mechOpt = CategoryOption::where('abbreviation', 'MECH')->first();
        $pg1Opt = CategoryOption::where('abbreviation', 'PG1')->first();

        $dummyPpt = UploadedFile::fake()->create('presentasi.pptx', 2048, 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
        $dummyPdf = UploadedFile::fake()->create('lampiran_data.pdf', 1024, 'application/pdf');

        $response = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $cic->id,
            'title' => 'Inovasi Panel Tenaga Surya Pabrik',
            'executive_summary' => 'Executive summary inovasi tenaga surya',
            'problem_statement' => 'Biaya energi listrik tinggi',
            'goal_statement' => 'Efisiensi energi 30%',
            'category_option_ids' => [$bOpt->id, $mechOpt->id, $pg1Opt->id],
            'member_employee_ids' => [$member1->id, $member2->id],
            'milestones' => [
                ['milestone' => 'Instalasi Inverter', 'target_date' => '2026-11-01', 'pic' => 'Dedi', 'status' => 'Plan'],
            ],
            'initiatives' => [
                ['initiative' => 'Pemasangan Solar Cell', 'description' => 'Pasang di atap gedung'],
            ],
            'files' => [$dummyPpt, $dummyPdf],
            'external_url' => 'https://youtu.be/dummyvideo123',
            'agree_originality' => true,
        ]);

        $project = Project::where('title', 'Inovasi Panel Tenaga Surya Pabrik')->first();
        $this->assertNotNull($project);
        $this->assertEquals('submitted', $project->status);
        $response->assertRedirect("/participant/projects/{$project->id}");

        // Assert supporting files stored
        $this->assertDatabaseHas('project_files', [
            'project_id' => $project->id,
            'original_name' => 'presentasi.pptx',
            'file_category' => 'supporting',
        ]);
        $this->assertDatabaseHas('project_files', [
            'project_id' => $project->id,
            'original_name' => 'lampiran_data.pdf',
            'file_category' => 'supporting',
        ]);

        // Assert video link stored
        $this->assertDatabaseHas('project_files', [
            'project_id' => $project->id,
            'external_url' => 'https://youtu.be/dummyvideo123',
            'file_category' => 'final_video',
        ]);
    }

    public function test_submit_validates_team_size_limits(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first(); // requires min 3 members

        $bOpt = CategoryOption::where('abbreviation', 'B')->first();

        // Submit with only 1 person (leader alone) -> should fail validation
        $response = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $cic->id,
            'title' => 'Project Gagal Tim Kurang',
            'executive_summary' => 'Ringkasan',
            'problem_statement' => 'Masalah',
            'goal_statement' => 'Sasaran',
            'category_option_ids' => [$bOpt->id],
            'member_employee_ids' => [], // 1 person total < 3 min
            'milestones' => [['milestone' => 'M1']],
            'initiatives' => [['initiative' => 'I1']],
            'agree_originality' => '1',
        ]);

        $response->assertSessionHasErrors('member_employee_ids');
    }

    public function test_participant_can_update_charter_and_creates_version_two_snapshot(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        // Create submitted project with v1
        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Awal v1',
            'status' => 'submitted',
            'registration_code' => 'BMECHPG1-002',
            'leader_employee_id' => $leader->employee_id,
        ]);

        $v1 = CharterVersion::create([
            'project_id' => $project->id,
            'version_no' => 1,
            'title' => 'Project Awal v1',
            'executive_summary' => 'Summary v1',
            'problem_statement' => 'Problem v1',
            'goal_statement' => 'Goal v1',
            'milestones' => [['milestone' => 'M1']],
            'initiatives' => [['initiative' => 'I1']],
            'change_note' => 'Initial',
            'created_by' => $leader->id,
        ]);
        $project->update(['current_version_id' => $v1->id]);

        // Submit update (v1 -> v2)
        $response = $this->actingAs($leader)->post("/participant/projects/{$project->id}/charter", [
            'title' => 'Project Terupdate v2',
            'executive_summary' => 'Summary v2 dengan data tambahan',
            'problem_statement' => 'Problem v2 diperjelas',
            'goal_statement' => 'Goal v2 terukur',
            'change_note' => 'Menambahkan data baseline metrik hasil verifikasi awal',
            'milestones' => [['milestone' => 'M1 Revised']],
            'initiatives' => [['initiative' => 'I1 Improved']],
        ]);

        $response->assertSessionHas('success');

        $project->refresh();
        $this->assertEquals('Project Terupdate v2', $project->title);

        // Verify v1 still exists
        $this->assertDatabaseHas('charter_versions', [
            'project_id' => $project->id,
            'version_no' => 1,
            'title' => 'Project Awal v1',
        ]);

        // Verify v2 exists and is current
        $this->assertDatabaseHas('charter_versions', [
            'project_id' => $project->id,
            'version_no' => 2,
            'title' => 'Project Terupdate v2',
            'change_note' => 'Menambahkan data baseline metrik hasil verifikasi awal',
        ]);
        $this->assertEquals(2, $project->currentVersion->version_no);
    }

    public function test_participant_can_upload_and_download_file(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project With Files',
            'status' => 'submitted',
            'registration_code' => 'BMECHPG1-003',
            'leader_employee_id' => $leader->employee_id,
        ]);

        $file = UploadedFile::fake()->create('charter_presentation.pdf', 1024, 'application/pdf');

        $uploadResponse = $this->actingAs($leader)->post("/participant/projects/{$project->id}/files", [
            'file' => $file,
            'file_category' => 'supporting',
        ]);

        $uploadResponse->assertSessionHas('success');

        $projectFile = ProjectFile::where('project_id', $project->id)->first();
        $this->assertNotNull($projectFile);
        $this->assertEquals('charter_presentation.pdf', $projectFile->original_name);

        // Leader can download file
        $downloadResponse = $this->actingAs($leader)->get("/participant/projects/{$project->id}/files/{$projectFile->id}/download");
        $downloadResponse->assertStatus(200);

        // Leader can preview file inline without forcing download
        $previewResponse = $this->actingAs($leader)->get("/participant/projects/{$project->id}/files/{$projectFile->id}/preview");
        $previewResponse->assertStatus(200);
        $previewResponse->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline', $previewResponse->headers->get('Content-Disposition') ?? '');

        // Test ?inline=1 query parameter on download route
        $inlineDownloadResponse = $this->actingAs($leader)->get("/participant/projects/{$project->id}/files/{$projectFile->id}/download?inline=1");
        $inlineDownloadResponse->assertStatus(200);
        $this->assertStringContainsString('inline', $inlineDownloadResponse->headers->get('Content-Disposition') ?? '');

        // Unauthorized participant (EMP1010 not in team) is blocked with 403
        $otherParticipant = Employee::where('employee_index', 'EMP1010')->first()->user;
        $forbiddenResponse = $this->actingAs($otherParticipant)->get("/participant/projects/{$project->id}/files/{$projectFile->id}/download");
        $forbiddenResponse->assertStatus(403);
    }

    public function test_participant_can_view_draft_project(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $draft = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Draft Pertanian',
            'status' => 'draft',
            'registration_code' => null,
            'leader_employee_id' => $leader->employee_id,
        ]);

        $response = $this->actingAs($leader)->get("/participant/projects/{$draft->id}");
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Participant/Projects/Show')
            ->where('project.id', $draft->id)
            ->where('project.status', 'draft')
        );
    }

    public function test_participant_can_load_wizard_with_existing_draft(): void
    {
        $leader = Employee::where('employee_index', 'EMP1007')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $draft = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Draft Inovasi Baru',
            'status' => 'draft',
            'leader_employee_id' => $leader->employee_id,
        ]);

        $response = $this->actingAs($leader)->get("/participant/projects/create?draft_id={$draft->id}");
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Participant/Projects/RegisterWizard')
            ->where('draftProject.id', $draft->id)
            ->where('draftProject.title', 'Draft Inovasi Baru')
        );
    }

    public function test_registration_code_avoids_collision_with_existing_codes(): void
    {
        $leader = Employee::where('employee_index', 'EMP1010')->first()->user;
        $k3 = Stream::where('code', Stream::CODE_K3)->first();

        // Seed a pre-existing project with SIGAP-001 without sequence table row
        $otherEmployee = Employee::where('employee_index', 'EMP1009')->first();
        Project::create([
            'stream_id' => $k3->id,
            'title' => 'Existing SIGAP Project',
            'status' => Project::STATUS_SUBMITTED,
            'registration_code' => 'SIGAP-001',
            'leader_employee_id' => $otherEmployee->id,
        ]);

        $catOptionId = $k3->categoryDimensions->flatMap->options->first()?->id;
        $member = Employee::where('employee_index', 'EMP1008')->first();

        // Submit new project in K3 stream
        $response = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $k3->id,
            'title' => 'New SIGAP Project',
            'category_option_ids' => $catOptionId ? [$catOptionId] : [],
            'member_employee_ids' => [$member->id],
            'agree_originality' => true,
            'executive_summary' => 'Summary',
            'problem_statement' => 'Problem',
            'goal_statement' => 'Goal',
            'milestones' => [['milestone' => 'M1', 'target_date' => '2026-10-01', 'pic' => 'PIC', 'status' => 'Pending']],
            'initiatives' => [['initiative' => 'I1', 'description' => 'Desc']],
        ]);

        $response->assertSessionHas('success');

        $newProject = Project::where('title', 'New SIGAP Project')->first();
        $this->assertNotNull($newProject);
        $this->assertEquals('SIGAP-002', $newProject->registration_code);
    }

    public function test_participant_leader_can_delete_submitted_project_double_submit(): void
    {
        $leaderEmployee = Employee::where('employee_index', 'EMP1007')->first();
        $leader = $leaderEmployee->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        // Create submitted project
        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Double Submit Inovasi',
            'status' => Project::STATUS_SUBMITTED,
            'registration_code' => 'BMECHPG1-999',
            'leader_employee_id' => $leaderEmployee->id,
        ]);

        $reason = 'Double submit pendaftaran oleh ketua';

        $response = $this->actingAs($leader)->delete("/participant/projects/{$project->id}", [
            'reason' => $reason,
        ]);

        $response->assertRedirect('/participant/dashboard');
        $response->assertSessionHas('success');

        $this->assertSoftDeleted('projects', [
            'id' => $project->id,
            'deletion_reason' => $reason,
            'deleted_by' => $leader->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'DELETE_PROJECT_BY_PARTICIPANT',
            'entity_id' => $project->id,
        ]);
    }

    public function test_non_leader_cannot_delete_submitted_project(): void
    {
        $leaderEmployee = Employee::where('employee_index', 'EMP1007')->first();
        $otherUser = Employee::where('employee_index', 'EMP1008')->first()->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Bukan Milik User',
            'status' => Project::STATUS_SUBMITTED,
            'registration_code' => 'BMECHPG1-998',
            'leader_employee_id' => $leaderEmployee->id,
        ]);

        $response = $this->actingAs($otherUser)->delete("/participant/projects/{$project->id}", [
            'reason' => 'Mencoba menghapus project orang lain',
        ]);

        $response->assertStatus(403);
        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'deleted_at' => null,
        ]);
    }

    public function test_participant_cannot_delete_verified_project(): void
    {
        $leaderEmployee = Employee::where('employee_index', 'EMP1007')->first();
        $leader = $leaderEmployee->user;
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Sudah Terverifikasi',
            'status' => Project::STATUS_VERIFIED,
            'registration_code' => 'BMECHPG1-997',
            'leader_employee_id' => $leaderEmployee->id,
        ]);

        $response = $this->actingAs($leader)->delete("/participant/projects/{$project->id}", [
            'reason' => 'Coba hapus project terverifikasi',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'deleted_at' => null,
        ]);
    }

    public function test_submit_and_update_charter_with_long_title_and_milestone_progress(): void
    {
        $leaderEmp = Employee::where('employee_index', 'EMP1007')->first();
        $leader = $leaderEmp->user;
        $member1 = Employee::where('employee_index', 'EMP1008')->first();
        $member2 = Employee::where('employee_index', 'EMP1009')->first();
        $cic = Stream::where('code', Stream::CODE_CIC)->first();
        $catOptionIds = $cic->categoryDimensions->map(fn ($d) => $d->options->first()?->id)->filter()->values()->all();

        $longTitle = str_repeat('Peningkatan Kualitas Nanas MD2 Terintegrasi ', 5); // ~220 chars (>150)
        $longBody = str_repeat("Detail analisis perbaikan proses di lapangan.\r\n", 45); // ~2115 chars with CRLF

        $submitRes = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $cic->id,
            'title' => $longTitle,
            'category_option_ids' => $catOptionIds,
            'member_employee_ids' => [$member1->id, $member2->id],
            'agree_originality' => true,
            'executive_summary' => $longBody,
            'problem_statement' => $longBody,
            'goal_statement' => str_repeat("Target penurunan reject 5%.\r\n", 30),
            'milestones' => [
                ['milestone' => 'Identifikasi Masalah', 'target_date' => '2026-10-01', 'pic' => $leaderEmp->full_name, 'status' => 'In Progress'],
            ],
            'initiatives' => [
                ['initiative' => 'Automasi Sortir', 'description' => 'Sensor optik'],
            ],
        ]);

        $submitRes->assertSessionHas('success');
        $project = Project::where('leader_employee_id', $leaderEmp->id)->latest('id')->first();
        $this->assertNotNull($project);
        $this->assertEquals(trim($longTitle), $project->title);

        // Update Charter v2 with long title + milestone status In Progress -> Done
        $updatedTitle = trim($longTitle).' Rev 2';
        $updateRes = $this->actingAs($leader)->post("/participant/projects/{$project->id}/charter", [
            'title' => $updatedTitle,
            'change_note' => 'Update status milestone menjadi Done',
            'executive_summary' => $longBody,
            'problem_statement' => $longBody,
            'goal_statement' => 'Target tercapai 100%',
            'milestones' => [
                ['milestone' => 'Identifikasi Masalah', 'target_date' => '2026-10-01', 'pic' => $leaderEmp->full_name, 'status' => 'Done'],
                ['milestone' => 'Implementasi Lapangan', 'target_date' => '2026-11-01', 'pic' => $member1->full_name, 'status' => 'In Progress'],
            ],
            'initiatives' => [
                ['initiative' => 'Automasi Sortir', 'description' => 'Sensor optik'],
            ],
        ]);

        $updateRes->assertSessionHas('success');
        $project->refresh();
        $this->assertEquals($updatedTitle, $project->title);
        $this->assertEquals(2, $project->currentVersion->version_no);
        $this->assertEquals('Done', $project->currentVersion->milestones[0]['status']);
    }

    public function test_quick_create_manual_employee_and_leader_can_manage_team_and_transfer_leadership(): void
    {
        $leaderEmp = Employee::where('employee_index', 'EMP1007')->first();
        $leader = $leaderEmp->user;
        $member1 = Employee::where('employee_index', 'EMP1008')->first();
        $member2 = Employee::where('employee_index', 'EMP1009')->first();
        $member3 = Employee::where('employee_index', 'EMP1010')->first();
        $cic = Stream::where('code', Stream::CODE_CIC)->first();

        // 1. Test quickCreate manual employee (anak magang)
        $quickRes = $this->actingAs($leader)->postJson('/api/employees/quick-create', [
            'full_name' => 'Atta Redian Naufal',
            'unit' => 'Production & Sourcing',
            'position' => 'Magang',
            'employee_index' => '',
        ]);
        $quickRes->assertStatus(201)->assertJsonPath('success', true);
        $manualEmpId = $quickRes->json('employee.id');
        $this->assertNotNull($manualEmpId);

        // 2. Create project with 3 members
        $project = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Serah Terima Tim',
            'status' => Project::STATUS_IN_VERIFICATION,
            'registration_code' => 'BMECHPG1-888',
            'leader_employee_id' => $leaderEmp->id,
        ]);
        $project->teamMembers()->createMany([
            ['employee_id' => $leaderEmp->id, 'member_role' => 'leader', 'can_edit' => true],
            ['employee_id' => $member1->id, 'member_role' => 'member', 'can_edit' => false],
            ['employee_id' => $member2->id, 'member_role' => 'member', 'can_edit' => false],
        ]);

        // 3. Transfer leadership to member1 and old leader leaves team (replaced by member3)
        $transferRes = $this->actingAs($leader)->post("/participant/projects/{$project->id}/team", [
            'leader_employee_id' => $member1->id,
            'member_employee_ids' => [$member1->id, $member2->id, $member3->id],
            'reason' => 'Mutasi ketua lama ke departemen lain',
        ]);

        $transferRes->assertRedirect('/participant/dashboard');
        $transferRes->assertSessionHas('success');

        $project->refresh();
        $this->assertEquals($member1->id, $project->leader_employee_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'TRANSFER_PROJECT_LEADER',
            'entity_id' => $project->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $member1->user->id,
            'type' => 'team_leader_changed',
        ]);
    }

    public function test_locked_registration_phase_blocks_new_submission_but_allows_revising_existing_project(): void
    {
        $leaderEmp = Employee::where('employee_index', 'EMP1007')->first();
        $leader = $leaderEmp->user;
        $member1 = Employee::where('employee_index', 'EMP1008')->first();
        $member2 = Employee::where('employee_index', 'EMP1009')->first();
        $cic = Stream::where('code', Stream::CODE_CIC)->first();
        $catOptionIds = $cic->categoryDimensions->map(fn ($d) => $d->options->first()?->id)->filter()->values()->all();

        // Create an already-submitted project before locking registration
        $existingProject = Project::create([
            'stream_id' => $cic->id,
            'title' => 'Project Sudah Disubmit Sebelum Tutup',
            'status' => Project::STATUS_SUBMITTED,
            'registration_code' => 'BMECHPG1-777',
            'leader_employee_id' => $leaderEmp->id,
        ]);

        // Lock registration phase for CIC
        $cic->phases()->where('phase_type', \App\Models\Phase::REGISTRATION)->update(['is_locked' => true]);

        // 1. New draft is blocked (403)
        $draftRes = $this->actingAs($leader)->postJson('/participant/projects/draft', [
            'stream_id' => $cic->id,
            'title' => 'Draft Setelah Tutup',
        ]);
        $draftRes->assertStatus(403);

        // 2. New submission is blocked (validation error on stream_id)
        $submitRes = $this->actingAs($leader)->post('/participant/projects/submit', [
            'stream_id' => $cic->id,
            'title' => 'Submit Baru Setelah Tutup',
            'category_option_ids' => $catOptionIds,
            'member_employee_ids' => [$member1->id, $member2->id],
            'agree_originality' => true,
            'executive_summary' => 'Summary',
            'problem_statement' => 'Problem',
            'goal_statement' => 'Goal',
            'milestones' => [['milestone' => 'M1', 'target_date' => '2026-10-01', 'pic' => 'PIC', 'status' => 'Plan']],
            'initiatives' => [['initiative' => 'I1', 'description' => 'Desc']],
        ]);
        $submitRes->assertSessionHasErrors('stream_id');

        // 3. Revising already-submitted project is STILL ALLOWED
        $reviseRes = $this->actingAs($leader)->post("/participant/projects/{$existingProject->id}/charter", [
            'title' => 'Project Sudah Disubmit (Revisi)',
            'change_note' => 'Revisi charter setelah registrasi ditutup',
            'executive_summary' => 'Updated Summary',
            'problem_statement' => 'Updated Problem',
            'goal_statement' => 'Updated Goal',
            'milestones' => [['milestone' => 'M1', 'target_date' => '2026-10-01', 'pic' => 'PIC', 'status' => 'Done']],
            'initiatives' => [['initiative' => 'I1', 'description' => 'Desc']],
        ]);
        $reviseRes->assertSessionHas('success');
        $this->assertEquals('Project Sudah Disubmit (Revisi)', $existingProject->fresh()->title);
    }
}
