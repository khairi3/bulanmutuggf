import React, { useState } from 'react';
import { Head, Link, useForm, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import Card from '@/Components/Card';
import Button from '@/Components/Button';
import Badge from '@/Components/Badge';
import Modal from '@/Components/Modal';
import Input from '@/Components/Input';
import Stepper from '@/Components/Stepper';
import FeedbackThread from '@/Components/FeedbackThread';
import DeleteProjectModal from '@/Components/DeleteProjectModal';
import EmployeeAutocomplete from '@/Components/EmployeeAutocomplete';
import {
    FileText,
    Users,
    Paperclip,
    History,
    Download,
    UploadCloud,
    Edit3,
    Plus,
    Trash2,
    CheckCircle2,
    Calendar,
    ArrowLeft,
    Lock,
    ExternalLink,
    MessageSquare,
    CheckCheck,
    Award,
    Sparkles,
    AlertTriangle,
    Send,
    Video,
    Eye,
    Presentation,
} from 'lucide-react';

export default function ProjectShow({ project }) {
    const { auth, certificates } = usePage().props;
    const [activeTab, setActiveTab] = useState('charter'); // 'charter', 'team', 'files', 'versions', 'feedback', 'convention'
    const [isEditCharterModalOpen, setIsEditCharterModalOpen] = useState(false);
    const [isManageTeamModalOpen, setIsManageTeamModalOpen] = useState(false);
    const [isUploadModalOpen, setIsUploadModalOpen] = useState(false);
    const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);

    // Finalise Project State (PAR-11)
    const [isFinaliseModalOpen, setIsFinaliseModalOpen] = useState(false);
    const [finaliseCodeInput, setFinaliseCodeInput] = useState('');
    const [finaliseError, setFinaliseError] = useState('');
    const [isFinalising, setIsFinalising] = useState(false);

    const currentVersion = project.current_version || project.versions?.[0];
    const isLeader = auth?.user?.employee?.id === project.leader_employee_id || auth?.user?.employee_id === project.leader_employee_id;
    const presentationFile = project.files?.find(f => f.file_category === 'final_presentation')
        || project.files?.find(f => {
            const ext = f.original_name?.toLowerCase().split('.').pop();
            return f.file_category === 'supporting' && ['pdf', 'pptx', 'ppt'].includes(ext);
        });
    const videoFile = project.files?.find(f => f.file_category === 'final_video')
        || project.files?.find(f => {
            const ext = f.original_name?.toLowerCase().split('.').pop();
            return f.file_category === 'supporting' && ['mp4', 'mov', 'webm'].includes(ext);
        });

    // Form Update Charter (v1 -> v2 versioning PAR-06)
    const buildInitialCharterData = () => ({
        title: currentVersion?.title || project.title || '',
        executive_summary: currentVersion?.executive_summary || '',
        problem_statement: currentVersion?.problem_statement || '',
        goal_statement: currentVersion?.goal_statement || '',
        change_note: '',
        milestones: Array.isArray(currentVersion?.milestones) && currentVersion.milestones.length > 0
            ? currentVersion.milestones.map((m) => ({
                milestone: m.milestone || '',
                target_date: m.target_date || '',
                pic: m.pic || '',
                status: m.status || 'Plan',
            }))
            : [{ milestone: '', target_date: '', pic: '', status: 'Plan' }],
        initiatives: Array.isArray(currentVersion?.initiatives) && currentVersion.initiatives.length > 0
            ? currentVersion.initiatives
            : [{ initiative: 'Inisiatif 1', description: '' }],
        results: currentVersion?.results || [],
    });

    const updateForm = useForm(buildInitialCharterData());

    const openEditCharterModal = () => {
        updateForm.clearErrors();
        updateForm.setData(buildInitialCharterData());
        setIsEditCharterModalOpen(true);
    };

    const handleMilestoneChange = (idx, field, value) => {
        const updated = [...updateForm.data.milestones];
        updated[idx] = { ...updated[idx], [field]: value };
        updateForm.setData('milestones', updated);
    };

    const handleAddMilestone = () => {
        updateForm.setData('milestones', [
            ...updateForm.data.milestones,
            { milestone: '', target_date: '', pic: '', status: 'Plan' },
        ]);
    };

    const handleRemoveMilestone = (idx) => {
        if (updateForm.data.milestones.length <= 1) return;
        updateForm.setData(
            'milestones',
            updateForm.data.milestones.filter((_, i) => i !== idx)
        );
    };

    const canManageTeam = isLeader
        && !project.is_locked
        && !['draft', 'finalised', 'judging', 'announced'].includes(project.status);

    // State & Form Kelola Anggota & Ketua Tim
    const [teamMembersDraft, setTeamMembersDraft] = useState([]);
    const [teamLeaderIdDraft, setTeamLeaderIdDraft] = useState(project.leader_employee_id);
    const [teamReason, setTeamReason] = useState('');
    const [teamError, setTeamError] = useState('');
    const [isSavingTeam, setIsSavingTeam] = useState(false);

    const openManageTeamModal = () => {
        const currentList = (project.team_members || [])
            .filter((tm) => tm.employee)
            .map((tm) => tm.employee);

        if (project.leader && !currentList.some((e) => e.id === project.leader.id)) {
            currentList.unshift(project.leader);
        }

        setTeamMembersDraft(currentList);
        setTeamLeaderIdDraft(project.leader_employee_id);
        setTeamReason('');
        setTeamError('');
        setIsManageTeamModalOpen(true);
    };

    const handleAddTeamMemberDraft = (emp) => {
        setTeamError('');
        if (teamMembersDraft.some((m) => m.id === emp.id)) {
            setTeamError(`${emp.full_name} sudah ada dalam daftar anggota tim.`);
            return;
        }
        const maxTeam = project.stream?.team_max;
        if (project.stream?.enable_team && maxTeam && teamMembersDraft.length >= maxTeam) {
            setTeamError(`Jumlah maksimal anggota tim untuk stream ini adalah ${maxTeam} orang.`);
            return;
        }
        setTeamMembersDraft((prev) => [...prev, emp]);
    };

    const handleRemoveTeamMemberDraft = (empId) => {
        setTeamError('');
        if (empId === teamLeaderIdDraft) {
            setTeamError('Tunjuk anggota lain sebagai Ketua Tim terlebih dahulu sebelum mengeluarkan orang ini.');
            return;
        }
        setTeamMembersDraft((prev) => prev.filter((m) => m.id !== empId));
    };

    const handleSaveTeam = (e) => {
        e?.preventDefault();
        setTeamError('');

        if (!teamLeaderIdDraft || !teamMembersDraft.some((m) => m.id === teamLeaderIdDraft)) {
            setTeamError('Pilih salah satu anggota tim sebagai Ketua Project.');
            return;
        }

        if (project.stream?.enable_team) {
            const minTeam = project.stream?.team_min || 1;
            const maxTeam = project.stream?.team_max || 20;
            if (teamMembersDraft.length < minTeam || teamMembersDraft.length > maxTeam) {
                setTeamError(`Jumlah anggota tim harus antara ${minTeam} sampai ${maxTeam} orang (saat ini ${teamMembersDraft.length} orang).`);
                return;
            }
        }

        if (teamReason.trim().length < 5) {
            setTeamError('Alasan perubahan susunan tim wajib diisi (minimal 5 karakter).');
            return;
        }

        setIsSavingTeam(true);
        router.post(
            `/participant/projects/${project.id}/team`,
            {
                leader_employee_id: teamLeaderIdDraft,
                member_employee_ids: teamMembersDraft.map((m) => m.id),
                reason: teamReason.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setIsManageTeamModalOpen(false);
                    setTeamReason('');
                },
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    setTeamError(Array.isArray(firstErr) ? firstErr[0] : (firstErr || 'Gagal memperbarui susunan tim.'));
                },
                onFinish: () => setIsSavingTeam(false),
            }
        );
    };

    // Form Upload File
    const [uploadCategory, setUploadCategory] = useState('supporting');
    const uploadForm = useForm({
        file: null,
        external_url: '',
        original_name: '',
        file_category: 'supporting',
    });

    const openUploadModal = (category = 'supporting') => {
        setUploadCategory(category);
        uploadForm.clearErrors();
        uploadForm.setData({
            file: null,
            external_url: '',
            original_name: '',
            file_category: category,
        });
        setIsUploadModalOpen(true);
    };

    const handleUpdateCharter = (e) => {
        e.preventDefault();
        updateForm.post(`/participant/projects/${project.id}/charter`, {
            onSuccess: () => {
                setIsEditCharterModalOpen(false);
                updateForm.reset('change_note');
            },
        });
    };

    const handleUploadFile = (e) => {
        e.preventDefault();
        uploadForm.post(`/participant/projects/${project.id}/files`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setIsUploadModalOpen(false);
                uploadForm.reset();
            },
        });
    };

    const handleFinalise = (e) => {
        e.preventDefault();
        if (!project.registration_code || finaliseCodeInput.trim() !== (project.registration_code || '').trim()) {
            setFinaliseError(`Kode konfirmasi salah. Harap ketik persis sama: ${project.registration_code || ''}`);
            return;
        }
        if (!presentationFile) {
            setFinaliseError('Wajib mengunggah Presentasi Final (PDF) sebelum Finalise.');
            return;
        }
        setIsFinalising(true);
        setFinaliseError('');
        router.post(`/participant/projects/${project.id}/finalise`, {
            confirmation_code: finaliseCodeInput,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsFinaliseModalOpen(false);
                setFinaliseCodeInput('');
            },
            onError: (errors) => {
                setFinaliseError(errors.status || errors.confirmation_code || errors.files || 'Gagal melakukan finalise.');
            },
            onFinish: () => setIsFinalising(false),
        });
    };

    const stateSteps = [
        { label: 'Draft' },
        { label: 'Submitted' },
        { label: 'Dalam Verifikasi' },
        { label: 'Terverifikasi' },
        { label: 'Lolos Seleksi' },
        { label: 'Finalised' },
        { label: 'Dinilai Juri' },
        { label: 'Hasil' },
    ];

    const getStatusIndex = (status) => {
        switch (status) {
            case 'draft': return 0;
            case 'submitted': return 1;
            case 'in_verification': return 2;
            case 'verified': return 3;
            case 'qualified': return 4;
            case 'finalised': return 5;
            case 'judging': return 6;
            case 'announced': return 7;
            default: return 1;
        }
    };

    return (
        <AppLayout
            header={
                <div className="space-y-3">
                    <div className="flex items-center gap-2">
                        <Link
                            href="/participant/dashboard"
                            className="text-xs font-semibold text-slate-500 hover:text-emerald-700 flex items-center gap-1"
                        >
                            <ArrowLeft className="w-3.5 h-3.5" />
                            <span>Kembali ke Dashboard</span>
                        </Link>
                    </div>

                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <div className="flex items-center gap-2.5">
                                <Badge status={project.status} />
                                {project.registration_code && (
                                    <span className="font-mono text-xs font-black bg-slate-900 text-white px-2.5 py-1 rounded-md shadow-xs tracking-wider">
                                        {project.registration_code}
                                    </span>
                                )}
                                <span className="text-xs font-semibold text-slate-500">
                                    {project.stream?.name}
                                </span>
                            </div>
                            <h1 className="text-2xl font-bold text-slate-900 tracking-tight mt-1.5">
                                {project.title}
                            </h1>
                        </div>

                        {!project.is_locked && project.status !== 'finalised' && (
                            <div className="flex items-center gap-2">
                                {project.status === 'draft' ? (
                                    <Button href={`/participant/projects/create?draft_id=${project.id}`} variant="primary">
                                        <Edit3 className="w-4 h-4 mr-2" />
                                        <span>Lanjutkan Pendaftaran Draft</span>
                                    </Button>
                                ) : (
                                    <>
                                        {isLeader && (project.status === 'submitted' || project.status === 'in_verification') && (
                                            <Button
                                                variant="secondary"
                                                onClick={() => setIsDeleteModalOpen(true)}
                                                className="text-rose-600 hover:text-rose-700 hover:bg-rose-50 border-rose-200"
                                                title="Hapus Project jika terjadi double submit"
                                            >
                                                <Trash2 className="w-4 h-4 mr-2 text-rose-500" />
                                                <span>Hapus Project</span>
                                            </Button>
                                        )}
                                        <Button variant="secondary" onClick={() => setIsUploadModalOpen(true)}>
                                            <UploadCloud className="w-4 h-4 mr-2" />
                                            <span>Unggah Berkas</span>
                                        </Button>
                                        <Button variant="primary" onClick={openEditCharterModal}>
                                            <Edit3 className="w-4 h-4 mr-2" />
                                            <span>Update Charter (Versi Baru)</span>
                                        </Button>
                                    </>
                                )}

                                {certificates?.isPublished && project.status !== 'draft' && (
                                    <a
                                        href={`/participant/projects/${project.id}/certificate`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold text-xs shadow-2xs transition"
                                    >
                                        <Award className="w-3.5 h-3.5 text-amber-600" />
                                        <span>
                                            {project.final_result?.award_title
                                                ? `Unduh Sertifikat Juara`
                                                : ['qualified', 'judging', 'finalised', 'announced'].includes(project.status)
                                                ? 'Unduh Sertifikat Finalis'
                                                : 'Unduh Sertifikat Peserta'}
                                        </span>
                                    </a>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            }
        >
            <Head title={`${project.registration_code || 'Project'} - ${project.title}`} />

            <div className="space-y-6">
                {/* E-CERTIFICATE PUBLISHED BANNER */}
                {certificates?.isPublished && project.status !== 'draft' && (
                    <div className="bg-gradient-to-r from-amber-500/15 via-emerald-500/10 to-teal-500/15 border border-amber-300 rounded-3xl p-5 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="flex items-center gap-3.5">
                            <div className="w-12 h-12 rounded-2xl bg-amber-500 text-white flex items-center justify-center shrink-0 shadow-md shadow-amber-500/30">
                                <Award className="w-6 h-6" />
                            </div>
                            <div>
                                <div className="flex flex-wrap items-center gap-2 mb-1">
                                    <div className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-amber-100 text-amber-900 border border-amber-300">
                                        E-Sertifikat Resmi Terbit
                                    </div>
                                    <div className={`inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider border ${
                                        project.final_result?.award_title
                                            ? 'bg-amber-200/80 text-amber-950 border-amber-400'
                                            : ['qualified', 'judging', 'finalised', 'announced'].includes(project.status)
                                            ? 'bg-emerald-100 text-emerald-900 border-emerald-300'
                                            : 'bg-slate-100 text-slate-800 border-slate-300'
                                    }`}>
                                        {project.final_result?.award_title
                                            ? `🏆 Kategori: Juara (${project.final_result.award_title})`
                                            : ['qualified', 'judging', 'finalised', 'announced'].includes(project.status)
                                            ? '⭐ Kategori: Finalis Convention Day'
                                            : '🎖️ Kategori: Participant (Peserta)'}
                                    </div>
                                </div>
                                <h3 className="font-black text-slate-900 text-sm sm:text-base">
                                    E-Sertifikat Penghargaan Tersedia untuk Anda
                                </h3>
                                <p className="text-xs text-slate-600 mt-0.5">
                                    Sertifikat personal atas nama <strong>{auth?.user?.employee?.full_name}</strong> berformat PDF A4 siap cetak dengan nomor seri dan QR Code verifikasi resmi.
                                </p>
                            </div>
                        </div>
                        <a
                            href={`/participant/projects/${project.id}/certificate`}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs shadow-md shadow-amber-600/20 hover:scale-[1.02] active:scale-[0.98] transition shrink-0"
                        >
                            <Download className="w-4 h-4" />
                            <span>Download E-Sertifikat Saya</span>
                        </a>
                    </div>
                )}

                {/* DRAFT NOTIFICATION BANNER */}
                {project.status === 'draft' && (
                    <div className="bg-amber-50 border border-amber-300 rounded-2xl p-5 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="flex items-start gap-3">
                            <div className="w-10 h-10 rounded-xl bg-amber-100 flex items-center justify-center shrink-0 mt-0.5">
                                <AlertTriangle className="w-5 h-5 text-amber-700" />
                            </div>
                            <div>
                                <h3 className="font-bold text-amber-900 text-sm">Project ini Masih Berstatus Draft</h3>
                                <p className="text-xs text-amber-800 mt-0.5 leading-relaxed">
                                    Pendaftaran project inovasi ini belum disubmit. Anda dapat melanjutkan pengisian data formulir untuk mendapatkan nomor registrasi resmi.
                                </p>
                            </div>
                        </div>
                        <Link
                            href={`/participant/projects/create?draft_id=${project.id}`}
                            className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs shadow-xs transition whitespace-nowrap self-start sm:self-auto"
                        >
                            <span>Lanjutkan Pendaftaran</span>
                            <ArrowRight className="w-4 h-4" />
                        </Link>
                    </div>
                )}

                {/* 1. Status Stepper */}
                <Card className="py-2 px-4">
                    <Stepper steps={stateSteps} currentStep={getStatusIndex(project.status)} />
                </Card>

                {/* 2. Sub-tab Navigation */}
                <div className="flex items-center gap-1.5 bg-white p-2 rounded-xl border border-slate-200 overflow-x-auto">
                    <button
                        type="button"
                        onClick={() => setActiveTab('charter')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                            activeTab === 'charter'
                                ? 'bg-emerald-600 text-white shadow-xs'
                                : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        <FileText className="w-4 h-4" />
                        <span>Project Charter</span>
                        {currentVersion && (
                            <span className="px-1.5 py-0.2 rounded text-[10px] bg-white/20">
                                v{currentVersion.version_no}
                            </span>
                        )}
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('team')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                            activeTab === 'team'
                                ? 'bg-emerald-600 text-white shadow-xs'
                                : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        <Users className="w-4 h-4" />
                        <span>Anggota Tim ({project.team_members?.length || 0})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('files')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                            activeTab === 'files'
                                ? 'bg-emerald-600 text-white shadow-xs'
                                : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        <Paperclip className="w-4 h-4" />
                        <span>Lampiran & Berkas ({project.files?.length || 0})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('versions')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                            activeTab === 'versions'
                                ? 'bg-emerald-600 text-white shadow-xs'
                                : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        <History className="w-4 h-4" />
                        <span>Riwayat Versi ({project.versions?.length || 0})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('feedback')}
                        className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                            activeTab === 'feedback'
                                ? 'bg-emerald-600 text-white shadow-xs'
                                : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        <MessageSquare className="w-4 h-4" />
                        <span>Catatan Verifikator ({project.feedbacks?.length || 0})</span>
                        {project.feedbacks?.some(f => !f.read_at) && (
                            <span className="w-2 h-2 rounded-full bg-rose-500 animate-pulse"></span>
                        )}
                    </button>

                    {/* CONVENTION DAY TAB (PAR-11) */}
                    {(['qualified', 'finalised', 'judging', 'announced'].includes(project.status)) && (
                        <button
                            type="button"
                            onClick={() => setActiveTab('convention')}
                            className={`flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-bold transition-all ${
                                activeTab === 'convention'
                                    ? 'bg-purple-600 text-white shadow-xs'
                                    : 'text-purple-700 bg-purple-50 hover:bg-purple-100'
                            }`}
                        >
                            <Award className="w-4 h-4" />
                            <span>Convention Day & Finalisasi</span>
                            {project.status === 'qualified' && (
                                <span className="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span>
                            )}
                        </button>
                    )}
                </div>

                {/* QUALIFIED NOTIFICATION BANNER */}
                {project.status === 'qualified' && (
                    <div className="bg-gradient-to-r from-emerald-700 via-emerald-600 to-green-600 text-white rounded-2xl p-5 shadow-lg flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="flex items-center gap-3">
                            <div className="w-12 h-12 rounded-xl bg-white/20 backdrop-blur-md flex items-center justify-center flex-shrink-0">
                                <Award className="w-6 h-6 text-white" />
                            </div>
                            <div>
                                <h3 className="font-black text-base">Selamat! Project Anda Lolos ke Convention Day!</h3>
                                <p className="text-xs text-emerald-100 mt-0.5">
                                    Segera lengkapi materi Presentasi Final (PDF) dan Video Inovasi, lalu lakukan Finalise Project sebelum batas waktu.
                                </p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setActiveTab('convention')}
                            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white text-emerald-800 font-bold text-xs shadow-md hover:bg-emerald-50 transition self-start sm:self-auto"
                        >
                            Materi Convention & Finalisasi →
                        </button>
                    </div>
                )}

                {/* TAB 1: CHARTER DETAIL */}
                {activeTab === 'charter' && (
                    <div className="space-y-6">
                        <Card
                            title="Ringkasan Eksekutif (Executive Summary)"
                            subtitle={`Versi ${currentVersion?.version_no || 1} · Diperbarui pada ${currentVersion?.created_at ? new Date(currentVersion.created_at).toLocaleDateString('id-ID') : '-'}`}
                        >
                            <p className="text-sm text-slate-700 leading-relaxed whitespace-pre-line">
                                {currentVersion?.executive_summary || 'Belum diisi.'}
                            </p>
                        </Card>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <Card title="Problem Statement (Akar Masalah)">
                                <p className="text-sm text-slate-700 leading-relaxed whitespace-pre-line">
                                    {currentVersion?.problem_statement || 'Belum diisi.'}
                                </p>
                            </Card>

                            <Card title="Goal Statement (Sasaran Target)">
                                <p className="text-sm text-slate-700 leading-relaxed whitespace-pre-line">
                                    {currentVersion?.goal_statement || 'Belum diisi.'}
                                </p>
                            </Card>
                        </div>

                        {/* Milestones */}
                        <Card title="Key Milestones & Rencana Implementasi">
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs text-slate-700">
                                    <thead className="bg-slate-50 text-slate-500 font-bold uppercase border-b border-slate-200">
                                        <tr>
                                            <th className="p-3">Tahapan Milestone</th>
                                            <th className="p-3">Target Tanggal</th>
                                            <th className="p-3">PIC</th>
                                            <th className="p-3">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {currentVersion?.milestones?.map((m, idx) => (
                                            <tr key={idx}>
                                                <td className="p-3 font-semibold text-slate-800">{m.milestone}</td>
                                                <td className="p-3 font-mono">{m.target_date || '-'}</td>
                                                <td className="p-3">{m.pic || '-'}</td>
                                                <td className="p-3">
                                                    <span
                                                        className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${
                                                            m.status === 'Done'
                                                                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                                                : m.status === 'In Progress'
                                                                    ? 'bg-amber-50 text-amber-700 border-amber-200'
                                                                    : 'bg-slate-100 text-slate-600 border-slate-200'
                                                        }`}
                                                    >
                                                        {m.status || 'Plan'}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Card>

                        {/* Initiatives */}
                        <Card title="Inisiatif Tindakan Perbaikan">
                            <div className="space-y-3">
                                {currentVersion?.initiatives?.map((init, idx) => (
                                    <div key={idx} className="p-3.5 rounded-xl border border-slate-200 bg-slate-50/50">
                                        <h5 className="font-bold text-sm text-slate-800">{init.initiative}</h5>
                                        <p className="text-xs text-slate-600 mt-1">{init.description || '-'}</p>
                                    </div>
                                ))}
                            </div>
                        </Card>
                    </div>
                )}

                {/* TAB 2: TIM PROJECT */}
                {activeTab === 'team' && (
                    <Card
                        title="Susunan Tim Perbaikan"
                        subtitle={
                            canManageTeam
                                ? 'Ketua Tim dapat menambah/menghapus anggota atau menyerahkan jabatan Ketua selama project belum difinalisasi.'
                                : 'Daftar ketua dan anggota tim yang terdaftar pada project ini.'
                        }
                        action={
                            canManageTeam && (
                                <Button size="sm" variant="primary" onClick={openManageTeamModal}>
                                    <Users className="w-3.5 h-3.5 mr-1.5" />
                                    <span>Kelola Anggota & Ketua</span>
                                </Button>
                            )
                        }
                    >
                        <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4">
                            {project.team_members?.map((tm) => {
                                const isLeader = tm.member_role === 'leader';
                                return (
                                    <div
                                        key={tm.id}
                                        className={`p-4 rounded-xl border ${
                                            isLeader
                                                ? 'border-emerald-300 bg-emerald-50/40 shadow-xs'
                                                : 'border-slate-200 bg-white'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between mb-2">
                                            <span
                                                className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${
                                                    isLeader ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-600'
                                                }`}
                                            >
                                                {isLeader ? 'Ketua Tim' : 'Anggota'}
                                            </span>
                                            <span className="font-mono text-xs text-slate-400 font-bold">
                                                {tm.employee?.employee_index}
                                            </span>
                                        </div>
                                        <h4 className="font-bold text-sm text-slate-900">{tm.employee?.full_name}</h4>
                                        <p className="text-xs text-slate-500 mt-0.5">{tm.employee?.position || '-'}</p>
                                        <div className="mt-3 pt-2 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-400">
                                            <span>Unit: {tm.employee?.unit || 'GGF'}</span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </Card>
                )}

                {/* TAB 3: LAMPIRAN & BERKAS (PAR-04, PAR-05, 3.7) */}
                {activeTab === 'files' && (
                    <Card
                        title="Daftar Berkas & Lampiran Pendukung"
                        subtitle="Berkas disimpan secara privat dan hanya dapat diunduh oleh anggota tim, evaluator, atau admin."
                        action={
                            <Button size="sm" onClick={() => setIsUploadModalOpen(true)}>
                                <Plus className="w-3.5 h-3.5 mr-1" />
                                <span>Tambah Berkas</span>
                            </Button>
                        }
                    >
                        {project.files?.length === 0 ? (
                            <div className="py-12 text-center text-slate-400">
                                Belum ada berkas yang diunggah. Klik tombol "Tambah Berkas" untuk mengunggah materi presentasi atau video.
                            </div>
                        ) : (
                            <div className="divide-y divide-slate-100">
                                {project.files.map((file) => {
                                    const isLink = Boolean(file.external_url);
                                    const rawExt = !isLink && file.original_name && file.original_name.includes('.')
                                        ? file.original_name.split('.').pop().toLowerCase()
                                        : '';
                                    const badgeLabel = isLink ? 'LINK' : (rawExt ? rawExt.slice(0, 4).toUpperCase() : 'FILE');

                                    const badgeStyle = isLink || ['mp4', 'mov', 'webm'].includes(rawExt)
                                        ? 'bg-purple-50 text-purple-700 border border-purple-200/80'
                                        : ['ppt', 'pptx'].includes(rawExt)
                                            ? 'bg-orange-50 text-orange-700 border border-orange-200/80'
                                            : rawExt === 'pdf'
                                                ? 'bg-rose-50 text-rose-700 border border-rose-200/80'
                                                : ['xls', 'xlsx', 'csv'].includes(rawExt)
                                                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200/80'
                                                    : 'bg-blue-50 text-blue-700 border border-blue-200/80';

                                    const categoryLabel = {
                                        final_video: 'Video Inovasi',
                                        final_presentation: 'Presentasi Final',
                                        supporting: 'Dokumen Pendukung',
                                        visit_photo: 'Foto Visit Lapangan',
                                    }[file.file_category] || file.file_category;

                                    return (
                                        <div key={file.id} className="py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                            <div className="flex items-center gap-3.5 min-w-0">
                                                <div className={`w-11 h-11 rounded-xl flex items-center justify-center font-extrabold text-[10px] tracking-tight shrink-0 ${badgeStyle}`}>
                                                    {isLink ? <Video className="w-5 h-5" /> : badgeLabel}
                                                </div>
                                                <div className="min-w-0">
                                                    <h5 className="font-bold text-sm text-slate-900 truncate" title={file.original_name || file.external_url}>
                                                        {file.original_name || file.external_url || 'Berkas'}
                                                    </h5>
                                                    {isLink && file.external_url && (
                                                        <p className="text-[11px] text-purple-600 truncate max-w-md mt-0.5">
                                                            {file.external_url}
                                                        </p>
                                                    )}
                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-slate-500 mt-1">
                                                        <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 font-semibold text-[11px]">
                                                            {categoryLabel}
                                                        </span>
                                                        {!isLink && file.formatted_size && (
                                                            <span>· {file.formatted_size}</span>
                                                        )}
                                                        <span className="text-slate-400">
                                                            · Diunggah oleh {file.uploader?.employee?.full_name || 'User'}
                                                        </span>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="flex items-center gap-2 shrink-0 sm:pl-2">
                                                {!isLink && (
                                                    <a
                                                        href={`/participant/projects/${project.id}/files/${file.id}/preview`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-purple-200 bg-purple-50/40 text-xs font-bold text-purple-700 hover:bg-purple-50 transition-colors"
                                                        title="Pratinjau langsung di peramban"
                                                    >
                                                        <Eye className="w-3.5 h-3.5" />
                                                        <span>Pratinjau</span>
                                                    </a>
                                                )}
                                                <a
                                                    href={`/participant/projects/${project.id}/files/${file.id}/download`}
                                                    target={isLink ? '_blank' : '_self'}
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors"
                                                >
                                                    {isLink ? <ExternalLink className="w-3.5 h-3.5" /> : <Download className="w-3.5 h-3.5" />}
                                                    <span>{isLink ? 'Buka Tautan' : 'Unduh'}</span>
                                                </a>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </Card>
                )}

                {/* TAB 4: RIWAYAT VERSI (PAR-06 SNAPSHOTS) */}
                {activeTab === 'versions' && (
                    <Card
                        title="Riwayat Versi Project Charter (Immutable Snapshots)"
                        subtitle="Setiap pembaruan charter tersimpan sebagai versi baru lengkap dengan catatan perubahannya"
                    >
                        <div className="space-y-4">
                            {project.versions?.map((ver) => (
                                <div
                                    key={ver.id}
                                    className={`p-4 rounded-xl border ${
                                        ver.id === project.current_version_id
                                            ? 'border-emerald-300 bg-emerald-50/30'
                                            : 'border-slate-200 bg-white'
                                    }`}
                                >
                                    <div className="flex items-center justify-between mb-2">
                                        <div className="flex items-center gap-2">
                                            <span className="font-black text-sm text-emerald-800 bg-emerald-100 px-2.5 py-0.5 rounded-md">
                                                Versi {ver.version_no}
                                            </span>
                                            {ver.id === project.current_version_id && (
                                                <span className="text-[11px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-full">
                                                    Versi Aktif
                                                </span>
                                            )}
                                        </div>
                                        <span className="text-xs text-slate-400 font-mono">
                                            {ver.created_at ? new Date(ver.created_at).toLocaleString('id-ID') : '-'}
                                        </span>
                                    </div>

                                    <h4 className="font-bold text-sm text-slate-900">{ver.title}</h4>
                                    <p className="text-xs text-slate-600 mt-1 italic">
                                        "{ver.change_note || 'Tidak ada catatan perubahan.'}"
                                    </p>
                                    <p className="text-[11px] text-slate-400 mt-2">
                                        Disimpan oleh: {ver.creator?.employee?.full_name || 'Anggota Tim'}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </Card>
                )}

                {/* TAB 5: CATATAN VERIFIKATOR (PAR-08, VER-05) */}
                {/* TAB 5: CATATAN VERIFIKATOR (PAR-08 & PAR-09) */}
                {activeTab === 'feedback' && (
                    <Card
                        title="Catatan & Diskusi Verifikator Lapangan"
                        subtitle="Tinjau catatan perbaikan, balas diskusi klarifikasi, dan tandai catatan yang sudah ditindaklanjuti."
                    >
                        <FeedbackThread
                            feedbacks={project.feedbacks || []}
                            isParticipant={true}
                            projectId={project.id}
                        />
                    </Card>
                )}

                {/* TAB 6: CONVENTION DAY & FINALISATION (PAR-11) */}
                {activeTab === 'convention' && (
                    <div className="space-y-6">
                        {/* Status Card */}
                        <div className={`p-6 rounded-3xl border shadow-sm ${
                            project.status === 'finalised' || project.is_locked
                                ? 'bg-purple-50/70 border-purple-200'
                                : 'bg-emerald-50/70 border-emerald-200'
                        }`}>
                            <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                                <div className="flex items-start gap-4">
                                    <div className={`w-12 h-12 rounded-2xl flex items-center justify-center flex-shrink-0 ${
                                        project.status === 'finalised' || project.is_locked
                                            ? 'bg-purple-600 text-white'
                                            : 'bg-emerald-600 text-white'
                                    }`}>
                                        {project.status === 'finalised' || project.is_locked ? (
                                            <Lock className="w-6 h-6" />
                                        ) : (
                                            <Award className="w-6 h-6" />
                                        )}
                                    </div>
                                    <div>
                                        <h3 className="text-lg font-black text-slate-900">
                                            {project.status === 'finalised' || project.is_locked
                                                ? 'Project Telah Difinalisasi & Terkunci'
                                                : 'Persiapan Materi Convention Day'}
                                        </h3>
                                        <p className="text-xs text-slate-600 mt-1 max-w-xl">
                                            {project.status === 'finalised' || project.is_locked
                                                ? `Project ini telah dikunci pada ${project.finalised_at ? new Date(project.finalised_at).toLocaleString('id-ID') : 'sebelumnya'}. Materi siap dinilai oleh Dewan Juri Convention Day.`
                                                : 'Unggah file Presentasi Final (PDF) dan tautan Video Inovasi Anda. Setelah materi lengkap, kunci project Anda melalui tombol Finalise Project di bawah.'}
                                        </p>
                                    </div>
                                </div>

                                {project.status === 'qualified' && !project.is_locked && (
                                    <button
                                        type="button"
                                        onClick={() => setIsFinaliseModalOpen(true)}
                                        disabled={!presentationFile}
                                        className="inline-flex items-center gap-2 px-5 py-3 rounded-2xl bg-purple-600 hover:bg-purple-700 text-white text-xs font-black shadow-lg shadow-purple-600/30 transition disabled:opacity-50 flex-shrink-0"
                                    >
                                        <Lock className="w-4 h-4" />
                                        Finalise Project (Kunci)
                                    </button>
                                )}
                            </div>
                        </div>

                        {/* Checklist & Upload Materials Grid */}
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                            {/* 1. Presentasi Final (PDF) */}
                            <div className="bg-white rounded-3xl border border-slate-200 p-6 shadow-sm space-y-4">
                                <div className="flex items-center justify-between">
                                    <div className="flex items-center gap-3">
                                        <div className="w-10 h-10 rounded-2xl bg-blue-50 text-blue-700 flex items-center justify-center">
                                            <FileText className="w-5 h-5" />
                                        </div>
                                        <div>
                                            <h4 className="font-extrabold text-slate-900 text-sm">Presentasi Final (PDF)</h4>
                                            <p className="text-[11px] text-slate-400">Wajib untuk Convention Day</p>
                                        </div>
                                    </div>
                                    {presentationFile ? (
                                        <span className="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200">
                                            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" /> Siap
                                        </span>
                                    ) : (
                                        <span className="inline-flex items-center gap-1 text-[11px] font-bold text-rose-700 bg-rose-50 px-2 py-0.5 rounded-full border border-rose-200">
                                            <AlertTriangle className="w-3.5 h-3.5 text-rose-600" /> Wajib
                                        </span>
                                    )}
                                </div>

                                {presentationFile ? (
                                    <div className="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-2">
                                        <p className="font-bold text-xs text-slate-800 truncate">{presentationFile.original_name}</p>
                                        <div className="flex items-center justify-between text-[11px] text-slate-500">
                                            <span>{presentationFile.size_bytes ? (presentationFile.size_bytes / (1024 * 1024)).toFixed(2) + ' MB' : '-'}</span>
                                            <div className="flex items-center gap-3">
                                                <a
                                                    href={`/participant/projects/${project.id}/files/${presentationFile.id}/preview`}
                                                    className="text-purple-700 font-bold hover:underline inline-flex items-center gap-1"
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    <Eye className="w-3.5 h-3.5" /> Pratinjau Web
                                                </a>
                                                <span className="text-slate-300">|</span>
                                                <a
                                                    href={`/participant/projects/${project.id}/files/${presentationFile.id}/download`}
                                                    className="text-emerald-700 font-bold hover:underline inline-flex items-center gap-1"
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    <Download className="w-3 h-3" /> Unduh
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                ) : (
                                    <div className="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-1">
                                        <p className="text-xs text-slate-500 italic">
                                            Belum ada dokumen materi presentasi final yang diunggah.
                                        </p>
                                        <p className="text-[11px] text-purple-600 font-medium">
                                            💡 Format PDF sangat disarankan untuk tampilan presentasi interaktif langsung di layar juri.
                                        </p>
                                    </div>
                                )}

                                {!project.is_locked && (
                                    <button
                                        type="button"
                                        onClick={() => openUploadModal('final_presentation')}
                                        className="w-full py-2.5 rounded-xl border border-dashed border-blue-300 bg-blue-50/50 hover:bg-blue-50 text-blue-700 font-bold text-xs transition flex items-center justify-center gap-2"
                                    >
                                        <UploadCloud className="w-4 h-4" />
                                        {presentationFile ? 'Ganti File Presentasi' : 'Unggah File Presentasi (PDF)'}
                                    </button>
                                )}
                            </div>

                            {/* 2. Video Inovasi */}
                            <div className="bg-white rounded-3xl border border-slate-200 p-6 shadow-sm space-y-4">
                                <div className="flex items-center justify-between">
                                    <div className="flex items-center gap-3">
                                        <div className="w-10 h-10 rounded-2xl bg-purple-50 text-purple-700 flex items-center justify-center">
                                            <Video className="w-5 h-5" />
                                        </div>
                                        <div>
                                            <h4 className="font-extrabold text-slate-900 text-sm">Video Inovasi</h4>
                                            <p className="text-[11px] text-slate-400">Berkas MP4 atau Tautan YouTube/Drive</p>
                                        </div>
                                    </div>
                                    {videoFile || project.video_url ? (
                                        <span className="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200">
                                            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" /> Tersedia
                                        </span>
                                    ) : (
                                        <span className="text-[11px] font-medium text-slate-400 bg-slate-100 px-2 py-0.5 rounded-full">
                                            Opsional
                                        </span>
                                    )}
                                </div>

                                {videoFile ? (
                                    <div className="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-2">
                                        <p className="font-bold text-xs text-slate-800 truncate">{videoFile.original_name}</p>
                                        <div className="flex items-center justify-between text-[11px] text-slate-500">
                                            <span>{videoFile.size_bytes ? (videoFile.size_bytes / (1024 * 1024)).toFixed(2) + ' MB' : '-'}</span>
                                            <a
                                                href={`/participant/projects/${project.id}/files/${videoFile.id}/download`}
                                                className="text-emerald-700 font-bold hover:underline inline-flex items-center gap-1"
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <Download className="w-3 h-3" /> Unduh
                                            </a>
                                        </div>
                                    </div>
                                ) : project.video_url ? (
                                    <div className="bg-slate-50 p-4 rounded-2xl border border-slate-200 text-xs">
                                        <span className="text-slate-400 text-[10px] uppercase font-bold">Tautan Eksternal</span>
                                        <p className="font-bold text-purple-700 truncate mt-0.5">{project.video_url}</p>
                                    </div>
                                ) : (
                                    <p className="text-xs text-slate-500 italic bg-slate-50 p-4 rounded-2xl border border-slate-200">
                                        Belum ada video inovasi yang dilampirkan.
                                    </p>
                                )}

                                {!project.is_locked && (
                                    <button
                                        type="button"
                                        onClick={() => openUploadModal('final_video')}
                                        className="w-full py-2.5 rounded-xl border border-dashed border-purple-300 bg-purple-50/50 hover:bg-purple-50 text-purple-700 font-bold text-xs transition flex items-center justify-center gap-2"
                                    >
                                        <UploadCloud className="w-4 h-4" />
                                        {videoFile ? 'Ganti Video' : 'Unggah Video / Tautan'}
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>
                )}
            </div>

            {/* MODAL KELOLA ANGGOTA & KETUA TIM */}
            <Modal
                isOpen={isManageTeamModalOpen}
                onClose={() => !isSavingTeam && setIsManageTeamModalOpen(false)}
                title="Kelola Anggota & Ketua Project"
                description={`Atur susunan tim atau serahkan jabatan Ketua Tim.${project.stream?.enable_team ? ` Ketentuan stream: ${project.stream.team_min}–${project.stream.team_max} orang.` : ''}`}
                maxWidth="xl"
                footer={
                    <>
                        <Button
                            variant="secondary"
                            disabled={isSavingTeam}
                            onClick={() => setIsManageTeamModalOpen(false)}
                        >
                            Batal
                        </Button>
                        <Button
                            variant="primary"
                            loading={isSavingTeam}
                            disabled={isSavingTeam || teamReason.trim().length < 5}
                            onClick={handleSaveTeam}
                        >
                            Simpan Perubahan Tim
                        </Button>
                    </>
                }
            >
                <form onSubmit={handleSaveTeam} className="space-y-4">
                    {teamError && (
                        <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-700 flex items-start gap-2">
                            <AlertTriangle className="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
                            <span>{teamError}</span>
                        </div>
                    )}

                    {/* Tambah Anggota via Autocomplete Master Data */}
                    <div>
                        <EmployeeAutocomplete
                            label="Tambah Anggota Baru (Master Data Karyawan)"
                            placeholder="Ketik Index/KIT atau Nama karyawan (min. 3 huruf)..."
                            showLevel={false}
                            onSelect={handleAddTeamMemberDraft}
                        />
                    </div>

                    {/* Daftar Anggota & Pemilih Ketua */}
                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <span className="text-xs font-bold text-slate-600 uppercase tracking-wider">
                                Daftar Tim Saat Ini ({teamMembersDraft.length} Orang)
                            </span>
                            {project.stream?.enable_team && (
                                <span className="text-xs font-semibold text-slate-500">
                                    Batas: {project.stream.team_min} – {project.stream.team_max} orang
                                </span>
                            )}
                        </div>

                        <div className="space-y-2 max-h-60 overflow-y-auto pr-1">
                            {teamMembersDraft.map((emp) => {
                                const isSelectedLeader = emp.id === teamLeaderIdDraft;
                                const isCurrentUser = emp.id === (auth?.user?.employee?.id || auth?.user?.employee_id);
                                return (
                                    <div
                                        key={emp.id}
                                        className={`p-3 rounded-xl border flex items-center justify-between gap-3 transition ${
                                            isSelectedLeader
                                                ? 'border-emerald-300 bg-emerald-50/50'
                                                : 'border-slate-200 bg-white'
                                        }`}
                                    >
                                        <div className="flex items-center gap-3 min-w-0">
                                            <div
                                                className={`w-8 h-8 rounded-lg font-bold text-xs flex items-center justify-center shrink-0 ${
                                                    isSelectedLeader
                                                        ? 'bg-emerald-600 text-white'
                                                        : 'bg-slate-100 text-slate-700'
                                                }`}
                                            >
                                                {emp.full_name?.charAt(0) || 'E'}
                                            </div>
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-bold text-sm text-slate-900 truncate">
                                                        {emp.full_name}
                                                    </span>
                                                    {isCurrentUser && (
                                                        <span className="text-[10px] font-semibold px-1.5 py-0.2 rounded bg-slate-100 text-slate-600">
                                                            Anda
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="text-[11px] text-slate-500 font-mono truncate">
                                                    {emp.employee_index} · {emp.unit || 'GGF'}
                                                </p>
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-2 shrink-0">
                                            {isSelectedLeader ? (
                                                <span className="inline-flex items-center gap-1 text-[11px] font-bold px-2.5 py-1 rounded-full bg-emerald-600 text-white">
                                                    <CheckCircle2 className="w-3 h-3" />
                                                    Ketua Tim
                                                </span>
                                            ) : (
                                                <>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setTeamError('');
                                                            setTeamLeaderIdDraft(emp.id);
                                                        }}
                                                        className="text-[11px] font-bold px-2.5 py-1 rounded-lg border border-emerald-200 bg-emerald-50/70 text-emerald-700 hover:bg-emerald-100 transition cursor-pointer"
                                                        title="Jadikan sebagai Ketua Tim baru"
                                                    >
                                                        Jadikan Ketua
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRemoveTeamMemberDraft(emp.id)}
                                                        className="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                                                        title={isCurrentUser ? 'Keluar dari tim ini' : 'Hapus dari tim'}
                                                    >
                                                        <Trash2 className="w-4 h-4" />
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    {/* Peringatan Serah Terima Ketua */}
                    {teamLeaderIdDraft !== project.leader_employee_id && (
                        <div className="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900 space-y-1">
                            <p className="font-bold flex items-center gap-1.5 text-amber-800">
                                <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0" />
                                <span>Perhatian: Pergantian Ketua Tim</span>
                            </p>
                            <p className="text-[11px] leading-relaxed">
                                Hak akses Ketua Tim akan berpindah ke{' '}
                                <strong>
                                    {teamMembersDraft.find((m) => m.id === teamLeaderIdDraft)?.full_name || 'Ketua Baru'}
                                </strong>
                                .{' '}
                                {teamMembersDraft.some(
                                    (m) => m.id === (auth?.user?.employee?.id || auth?.user?.employee_id)
                                )
                                    ? 'Anda akan tetap berada di tim sebagai Anggota (atau klik ikon hapus di samping nama Anda jika ingin keluar dari tim sekalian).'
                                    : 'Anda memilih keluar dari tim sekalian, sehingga setelah disimpan Anda akan diarahkan kembali ke Dashboard Peserta.'}
                            </p>
                        </div>
                    )}

                    {/* Wajib Alasan Perubahan */}
                    <div className="pt-2 border-t border-slate-100">
                        <label className="block text-sm font-semibold text-slate-800 mb-1">
                            Alasan Perubahan Tim / Ketua <span className="text-rose-500">*</span>
                        </label>
                        <textarea
                            rows={2}
                            maxLength={500}
                            placeholder="Contoh: Mutasi anggota ke unit lain / serah terima ketua project ke PIC operasional..."
                            value={teamReason}
                            onChange={(e) => {
                                setTeamReason(e.target.value);
                                setTeamError('');
                            }}
                            className="w-full p-2.5 rounded-lg border border-slate-300 text-xs focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500"
                            required
                        />
                        <p className="text-[11px] text-slate-400 mt-1">
                            Alasan wajib diisi (min. 5 karakter) untuk tercatat di Audit Log dan dikirimkan sebagai notifikasi ke anggota terkait.
                        </p>
                    </div>
                </form>
            </Modal>

            {/* MODAL UPDATE CHARTER (PAR-06) */}
            <Modal
                isOpen={isEditCharterModalOpen}
                onClose={() => setIsEditCharterModalOpen(false)}
                title="Pembaruan Project Charter (Snapshot Versi Baru)"
                description="Perubahan akan disimpan sebagai versi baru tanpa menghapus riwayat versi sebelumnya."
                maxWidth="xl"
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setIsEditCharterModalOpen(false)}>
                            Batal
                        </Button>
                        <Button
                            variant="primary"
                            loading={updateForm.processing}
                            onClick={handleUpdateCharter}
                        >
                            Simpan Versi Baru
                        </Button>
                    </>
                }
            >
                <form className="space-y-4">
                    <Input
                        id="title_edit"
                        label="Judul Project"
                        value={updateForm.data.title}
                        onChange={(e) => updateForm.setData('title', e.target.value)}
                        error={updateForm.errors.title}
                        required
                    />

                    <div>
                        <Input
                            id="change_note"
                            label="Catatan Perubahan (Wajib diisi)"
                            placeholder="Contoh: Menambahkan data metrik baseline dan revisi milestone fase 2"
                            value={updateForm.data.change_note}
                            onChange={(e) => updateForm.setData('change_note', e.target.value)}
                            error={updateForm.errors.change_note}
                            required
                        />
                    </div>

                    <div>
                        <label className="block text-sm font-semibold text-slate-800 mb-1">
                            Executive Summary
                        </label>
                        <textarea
                            rows={3}
                            value={updateForm.data.executive_summary}
                            onChange={(e) => updateForm.setData('executive_summary', e.target.value)}
                            className="w-full p-2.5 rounded-lg border border-slate-300 text-sm"
                        />
                    </div>

                    <div>
                        <label className="block text-sm font-semibold text-slate-800 mb-1">
                            Problem Statement
                        </label>
                        <textarea
                            rows={3}
                            value={updateForm.data.problem_statement}
                            onChange={(e) => updateForm.setData('problem_statement', e.target.value)}
                            className="w-full p-2.5 rounded-lg border border-slate-300 text-sm"
                        />
                    </div>

                    <div>
                        <label className="block text-sm font-semibold text-slate-800 mb-1">
                            Goal Statement
                        </label>
                        <textarea
                            rows={2}
                            value={updateForm.data.goal_statement}
                            onChange={(e) => updateForm.setData('goal_statement', e.target.value)}
                            className="w-full p-2.5 rounded-lg border border-slate-300 text-sm"
                        />
                    </div>

                    {/* Key Milestones Progress Editor */}
                    <div className="pt-3 border-t border-slate-200 space-y-2.5">
                        <div className="flex items-center justify-between">
                            <div>
                                <label className="block text-sm font-semibold text-slate-800">
                                    Key Milestones & Progres Implementasi
                                </label>
                                <p className="text-[11px] text-slate-500">
                                    Perbarui status tahapan (Plan → In Progress → Done) sesuai progres di lapangan.
                                </p>
                            </div>
                            <Button type="button" variant="outline" size="sm" onClick={handleAddMilestone}>
                                <Plus className="w-3.5 h-3.5 mr-1" />
                                <span>Tambah</span>
                            </Button>
                        </div>

                        {updateForm.errors.milestones && (
                            <p className="text-xs text-rose-600 font-semibold">{updateForm.errors.milestones}</p>
                        )}

                        <div className="space-y-2.5 max-h-60 overflow-y-auto pr-1">
                            {updateForm.data.milestones.map((m, idx) => (
                                <div
                                    key={idx}
                                    className="p-3 rounded-xl border border-slate-200 bg-slate-50/70 space-y-2"
                                >
                                    <div className="flex items-center gap-2">
                                        <span className="w-5 h-5 rounded-full bg-slate-200 text-slate-700 text-[10px] font-bold flex items-center justify-center shrink-0">
                                            {idx + 1}
                                        </span>
                                        <input
                                            type="text"
                                            placeholder="Nama tahapan milestone..."
                                            value={m.milestone}
                                            onChange={(e) => handleMilestoneChange(idx, 'milestone', e.target.value)}
                                            className="flex-1 p-2 rounded-lg border border-slate-300 text-xs bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500"
                                            required
                                        />
                                        <button
                                            type="button"
                                            disabled={updateForm.data.milestones.length <= 1}
                                            onClick={() => handleRemoveMilestone(idx)}
                                            className="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 disabled:opacity-30 transition"
                                            title="Hapus tahapan"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 pl-7">
                                        <div>
                                            <label className="block text-[10px] font-semibold text-slate-500 mb-0.5">
                                                Target Tanggal
                                            </label>
                                            <input
                                                type="date"
                                                value={m.target_date || ''}
                                                onChange={(e) => handleMilestoneChange(idx, 'target_date', e.target.value)}
                                                className="w-full p-1.5 rounded-lg border border-slate-300 text-xs bg-white"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[10px] font-semibold text-slate-500 mb-0.5">
                                                PIC
                                            </label>
                                            <input
                                                type="text"
                                                placeholder="Nama PIC"
                                                value={m.pic || ''}
                                                onChange={(e) => handleMilestoneChange(idx, 'pic', e.target.value)}
                                                className="w-full p-1.5 rounded-lg border border-slate-300 text-xs bg-white"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[10px] font-semibold text-slate-500 mb-0.5">
                                                Status Progres
                                            </label>
                                            <select
                                                value={m.status || 'Plan'}
                                                onChange={(e) => handleMilestoneChange(idx, 'status', e.target.value)}
                                                className={`w-full p-1.5 rounded-lg border text-xs font-bold ${
                                                    m.status === 'Done'
                                                        ? 'bg-emerald-50 border-emerald-300 text-emerald-800'
                                                        : m.status === 'In Progress'
                                                            ? 'bg-amber-50 border-amber-300 text-amber-800'
                                                            : 'bg-white border-slate-300 text-slate-700'
                                                }`}
                                            >
                                                <option value="Plan">Plan</option>
                                                <option value="In Progress">In Progress</option>
                                                <option value="Done">Done</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </form>
            </Modal>

            {/* MODAL UPLOAD FILE */}
            <Modal
                isOpen={isUploadModalOpen}
                onClose={() => setIsUploadModalOpen(false)}
                title={
                    uploadCategory === 'final_presentation'
                        ? 'Unggah Materi Presentasi Final (PDF / PPTX)'
                        : uploadCategory === 'final_video'
                            ? 'Unggah / Perbarui Video Inovasi Final'
                            : 'Unggah Berkas Pendukung Project'
                }
                description={
                    uploadCategory === 'final_presentation'
                        ? 'Unggah berkas presentasi akhir Anda untuk dinilai oleh Dewan Juri. Berkas ini akan langsung dipratinjau pada layar penilaian Convention Day.'
                        : uploadCategory === 'final_video'
                            ? 'Unggah berkas video MP4 (maks. 100 MB) atau masukkan link video eksternal (YouTube / Google Drive).'
                            : 'Lampirkan dokumen pendukung PDF, Excel, PowerPoint, atau gambar dokumentasi inovasi.'
                }
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setIsUploadModalOpen(false)}>
                            Batal
                        </Button>
                        <Button
                            variant="primary"
                            loading={uploadForm.processing}
                            onClick={handleUploadFile}
                        >
                            Unggah
                        </Button>
                    </>
                }
            >
                <form className="space-y-4">
                    {/* Error Alerts */}
                    {Object.keys(uploadForm.errors).length > 0 && (
                        <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs space-y-1">
                            <div className="font-bold flex items-center gap-1.5">
                                <AlertTriangle className="w-4 h-4 text-rose-600 shrink-0" />
                                Gagal mengunggah berkas:
                            </div>
                            {Object.values(uploadForm.errors).map((err, idx) => (
                                <p key={idx} className="pl-5 text-rose-700 font-medium">• {err}</p>
                            ))}
                        </div>
                    )}

                    {/* Category Indicator / Selector */}
                    {uploadCategory === 'final_presentation' ? (
                        <div className="flex items-center gap-2 p-3 bg-purple-50 rounded-xl border border-purple-200 text-xs text-purple-900 font-semibold">
                            <Presentation className="w-4 h-4 text-purple-700 shrink-0" />
                            <span>Kategori: Materi Presentasi Final Convention (Wajib)</span>
                        </div>
                    ) : uploadCategory === 'final_video' ? (
                        <div className="flex items-center gap-2 p-3 bg-blue-50 rounded-xl border border-blue-200 text-xs text-blue-900 font-semibold">
                            <Video className="w-4 h-4 text-blue-700 shrink-0" />
                            <span>Kategori: Video Inovasi Final</span>
                        </div>
                    ) : (
                        <div>
                            <label className="block text-sm font-semibold text-slate-800 mb-1">
                                Kategori Berkas
                            </label>
                            <select
                                value={uploadForm.data.file_category}
                                onChange={(e) => uploadForm.setData('file_category', e.target.value)}
                                className="w-full p-2.5 rounded-lg border border-slate-300 text-sm"
                            >
                                <option value="supporting">Dokumen Pendukung Umum</option>
                                <option value="final_presentation">Materi Presentasi Final Convention (PDF)</option>
                                <option value="final_video">Video Inovasi Final (MP4)</option>
                            </select>
                        </div>
                    )}

                    {/* File Picker */}
                    <div>
                        <label className="block text-sm font-semibold text-slate-800 mb-1.5">
                            {uploadCategory === 'final_presentation'
                                ? 'Pilih Berkas Presentasi (Format PDF Sangat Disarankan, Maks. 50 MB)'
                                : uploadCategory === 'final_video'
                                    ? 'Pilih Berkas Video (MP4 / WebM, Maks. 100 MB)'
                                    : 'Pilih Berkas Komputer/HP (Maks. 50 MB)'}
                        </label>
                        <input
                            key={uploadCategory}
                            type="file"
                            accept={
                                uploadCategory === 'final_presentation'
                                    ? '.pdf,.pptx,.ppt'
                                    : uploadCategory === 'final_video'
                                        ? '.mp4,.mov,.webm'
                                        : '.pdf,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.mp4'
                            }
                            onChange={(e) => {
                                if (e.target.files && e.target.files[0]) {
                                    uploadForm.setData('file', e.target.files[0]);
                                }
                            }}
                            className="block w-full text-xs text-slate-500 file:mr-4 file:py-2.5 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-purple-50 file:text-purple-700 hover:file:bg-purple-100 cursor-pointer border border-slate-200 rounded-xl p-1.5"
                        />

                        {uploadForm.data.file && (
                            <div className="mt-2 p-2.5 bg-emerald-50 rounded-xl border border-emerald-200 text-xs text-emerald-800 flex items-center justify-between">
                                <span className="font-semibold truncate max-w-xs">✓ Berkas terpilih: {uploadForm.data.file.name}</span>
                                <span className="text-[11px] text-emerald-600 font-medium">
                                    ({(uploadForm.data.file.size / (1024 * 1024)).toFixed(2)} MB)
                                </span>
                            </div>
                        )}
                        {uploadForm.errors.file && (
                            <p className="text-xs text-rose-600 mt-1 font-semibold">{uploadForm.errors.file}</p>
                        )}
                    </div>

                    {/* External URL for video/supporting */}
                    {uploadCategory !== 'final_presentation' && (
                        <div className="pt-2 border-t border-slate-100">
                            <Input
                                id="external_url_upload"
                                label="Atau Tautan Video Eksternal (Google Drive / YouTube)"
                                placeholder="https://drive.google.com/... atau https://youtu.be/..."
                                value={uploadForm.data.external_url}
                                onChange={(e) => uploadForm.setData('external_url', e.target.value)}
                            />
                            {uploadForm.data.external_url && (
                                <div className="mt-2">
                                    <Input
                                        id="video_title"
                                        label="Judul Video Eksternal"
                                        placeholder="Contoh: Video Dokumentasi Lapangan Mesin Sortir"
                                        value={uploadForm.data.original_name}
                                        onChange={(e) => uploadForm.setData('original_name', e.target.value)}
                                    />
                                </div>
                            )}
                        </div>
                    )}
                </form>
            </Modal>

            {/* MODAL FINALISE PROJECT (PAR-11) */}
            <Modal
                isOpen={isFinaliseModalOpen}
                onClose={() => setIsFinaliseModalOpen(false)}
                title="Konfirmasi Finalise Project"
                description="Tindakan ini akan mengunci seluruh data dan berkas project secara permanen untuk penilaian Convention Day."
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setIsFinaliseModalOpen(false)}>
                            Batal
                        </Button>
                        <Button
                            variant="primary"
                            loading={isFinalising}
                            disabled={!project.registration_code || finaliseCodeInput.trim() !== (project.registration_code || '').trim()}
                            onClick={handleFinalise}
                        >
                            Konfirmasi & Kunci Permanen
                        </Button>
                    </>
                }
            >
                <form onSubmit={handleFinalise} className="space-y-4">
                    <div className="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-xs text-amber-900 space-y-2">
                        <div className="flex items-center gap-2 font-bold text-amber-800">
                            <AlertTriangle className="w-4 h-4 text-amber-600" />
                            <span>Perhatian Sebelum Mengunci:</span>
                        </div>
                        <ul className="list-disc pl-4 space-y-1">
                            <li>Pastikan berkas presentasi PDF final sudah lengkap dan benar.</li>
                            <li>Setelah difinalisasi, Anda <strong>tidak dapat lagi mengubah isi charter atau mengunggah revisi berkas</strong>.</li>
                            <li>Project akan langsung masuk antrean penilaian Dewan Juri.</li>
                        </ul>
                    </div>

                    {finaliseError && (
                        <div className="bg-rose-50 border border-rose-200 rounded-xl p-3 text-xs text-rose-700">
                            {finaliseError}
                        </div>
                    )}

                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1">
                            Ketikkan persis kode registrasi berikut untuk konfirmasi:
                        </label>
                        <div className="font-mono text-sm font-black bg-slate-100 p-2.5 rounded-xl border border-slate-200 text-slate-800 text-center select-all">
                            {project.registration_code || '-'}
                        </div>
                        <input
                            type="text"
                            placeholder={project.registration_code ? `Ketik: ${project.registration_code}` : ''}
                            value={finaliseCodeInput}
                            onChange={(e) => {
                                setFinaliseCodeInput(e.target.value);
                                setFinaliseError('');
                            }}
                            className="mt-2 w-full p-2.5 rounded-xl border border-slate-300 text-center font-mono text-sm font-bold focus:ring-2 focus:ring-purple-500 focus:outline-none"
                        />
                    </div>
                </form>
            </Modal>

            {/* Modal Konfirmasi Hapus Project Submitted (Double Submit) */}
            <DeleteProjectModal
                isOpen={isDeleteModalOpen}
                onClose={() => setIsDeleteModalOpen(false)}
                project={{
                    ...project,
                    leader_name: project.leader?.full_name || auth?.user?.employee?.full_name,
                    stream_name: project.stream?.name,
                    unit: project.leader?.unit || auth?.user?.employee?.unit,
                }}
                deleteUrl={`/participant/projects/${project.id}`}
                title="Hapus Project Terdaftar (Double Submit)?"
                description="Batalkan pendaftaran project ini jika terjadi double submit atau kesalahan pengajuan."
                noticeText="Project ini akan dibatalkan dan dihapus dari sistem verifikasi. Anggota tim dapat didaftarkan kembali pada project inovasi lainnya."
                presets={[
                    'Double submit / pendaftaran ganda',
                    'Salah pilih stream atau kategori inovasi',
                    'Perubahan anggota tim / ingin daftar ulang',
                    'Dibatalkan oleh kesepakatan tim',
                ]}
                requiredReason={false}
                defaultReason="Double submit / pendaftaran ganda"
                confirmButtonText="Hapus & Batalkan Project"
            />
        </AppLayout>
    );
}
