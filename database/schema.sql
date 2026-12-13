-- ============================================================================
-- Capstone Nexus - Complete PostgreSQL Relational Database Schema
-- University Project Supervision, Progress Monitoring, and Evaluation System
-- ============================================================================

-- Drop tables in reverse dependency order if recreating
DROP TABLE IF EXISTS audit_logs CASCADE;
DROP TABLE IF EXISTS notifications CASCADE;
DROP TABLE IF EXISTS evaluation_scores CASCADE;
DROP TABLE IF EXISTS evaluations CASCADE;
DROP TABLE IF EXISTS evaluation_rubrics CASCADE;
DROP TABLE IF EXISTS review_assignments CASCADE;
DROP TABLE IF EXISTS review_rounds CASCADE;
DROP TABLE IF EXISTS feedback CASCADE;
DROP TABLE IF EXISTS meeting_actions CASCADE;
DROP TABLE IF EXISTS meetings CASCADE;
DROP TABLE IF EXISTS document_versions CASCADE;
DROP TABLE IF EXISTS documents CASCADE;
DROP TABLE IF EXISTS tasks CASCADE;
DROP TABLE IF EXISTS milestones CASCADE;
DROP TABLE IF EXISTS guide_allocations CASCADE;
DROP TABLE IF EXISTS proposals CASCADE;
DROP TABLE IF EXISTS projects CASCADE;
DROP TABLE IF EXISTS team_members CASCADE;
DROP TABLE IF EXISTS teams CASCADE;
DROP TABLE IF EXISTS faculty_profiles CASCADE;
DROP TABLE IF EXISTS student_profiles CASCADE;
DROP TABLE IF EXISTS academic_cycles CASCADE;
DROP TABLE IF EXISTS departments CASCADE;
DROP TABLE IF EXISTS users CASCADE;
DROP TABLE IF EXISTS roles CASCADE;

-- 1. ROLES
CREATE TABLE roles (
    id SERIAL PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE,
    display_name VARCHAR(100) NOT NULL,
    description TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 2. USERS
CREATE TABLE users (
    id SERIAL PRIMARY KEY,
    role_id INT NOT NULL REFERENCES roles(id) ON DELETE RESTRICT,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    phone VARCHAR(25),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive', 'pending', 'suspended')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_users_email ON users(email);
CREATE INDEX idx_users_role_id ON users(role_id);
CREATE INDEX idx_users_status ON users(status);

-- 3. DEPARTMENTS
CREATE TABLE departments (
    id SERIAL PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    description TEXT,
    head_of_department VARCHAR(150),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 4. ACADEMIC CYCLES
CREATE TABLE academic_cycles (
    id SERIAL PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT FALSE,
    min_team_size INT NOT NULL DEFAULT 2 CHECK (min_team_size > 0),
    max_team_size INT NOT NULL DEFAULT 4 CHECK (max_team_size >= min_team_size),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_cycle_dates CHECK (end_date > start_date)
);
CREATE INDEX idx_academic_cycles_active ON academic_cycles(is_active);

-- 5. STUDENT PROFILES
CREATE TABLE student_profiles (
    user_id INT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    roll_number VARCHAR(50) NOT NULL UNIQUE,
    department_id INT NOT NULL REFERENCES departments(id) ON DELETE RESTRICT,
    batch_year INT NOT NULL,
    cgpa NUMERIC(4,2),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_student_department ON student_profiles(department_id);

-- 6. FACULTY PROFILES
CREATE TABLE faculty_profiles (
    user_id INT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    employee_id VARCHAR(50) NOT NULL UNIQUE,
    department_id INT NOT NULL REFERENCES departments(id) ON DELETE RESTRICT,
    designation VARCHAR(100) NOT NULL,
    specialization TEXT,
    max_teams_capacity INT NOT NULL DEFAULT 4 CHECK (max_teams_capacity >= 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_faculty_department ON faculty_profiles(department_id);

-- 7. TEAMS
CREATE TABLE teams (
    id SERIAL PRIMARY KEY,
    team_code VARCHAR(50) NOT NULL UNIQUE,
    team_name VARCHAR(150) NOT NULL,
    academic_cycle_id INT NOT NULL REFERENCES academic_cycles(id) ON DELETE RESTRICT,
    department_id INT NOT NULL REFERENCES departments(id) ON DELETE RESTRICT,
    created_by_student_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    status VARCHAR(30) NOT NULL DEFAULT 'forming' CHECK (status IN ('forming', 'formed', 'locked', 'archived')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_teams_cycle_dept ON teams(academic_cycle_id, department_id);

-- 8. TEAM MEMBERS
CREATE TABLE team_members (
    id SERIAL PRIMARY KEY,
    team_id INT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
    student_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role_in_team VARCHAR(30) NOT NULL DEFAULT 'member' CHECK (role_in_team IN ('leader', 'member')),
    joined_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_team_student UNIQUE (team_id, student_id)
);
CREATE INDEX idx_team_members_student ON team_members(student_id);

-- 9. PROJECTS
CREATE TABLE projects (
    id SERIAL PRIMARY KEY,
    project_code VARCHAR(50) NOT NULL UNIQUE,
    team_id INT NOT NULL UNIQUE REFERENCES teams(id) ON DELETE RESTRICT,
    academic_cycle_id INT NOT NULL REFERENCES academic_cycles(id) ON DELETE RESTRICT,
    department_id INT NOT NULL REFERENCES departments(id) ON DELETE RESTRICT,
    title VARCHAR(255) NOT NULL,
    abstract TEXT NOT NULL,
    domain VARCHAR(100),
    status VARCHAR(40) NOT NULL DEFAULT 'proposal_submitted' 
        CHECK (status IN ('proposal_submitted', 'proposal_revision_requested', 'proposal_approved', 'proposal_rejected', 'in_progress', 'under_review', 'completed', 'archived')),
    final_submission_status VARCHAR(40) NOT NULL DEFAULT 'not_submitted'
        CHECK (final_submission_status IN ('not_submitted', 'submitted', 'revision_required', 'accepted', 'rejected')),
    final_submitted_at TIMESTAMPTZ,
    final_submission_notes TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_projects_status ON projects(status);
CREATE INDEX idx_projects_cycle ON projects(academic_cycle_id);

-- 10. PROPOSALS
CREATE TABLE proposals (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    version_number INT NOT NULL DEFAULT 1,
    title VARCHAR(255) NOT NULL,
    problem_statement TEXT NOT NULL,
    proposed_solution TEXT NOT NULL,
    methodology TEXT,
    expected_outcomes TEXT,
    technologies TEXT,
    status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'revision_requested')),
    reviewed_by_user_id INT REFERENCES users(id) ON DELETE SET NULL,
    reviewer_comments TEXT,
    reviewed_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_project_proposal_ver UNIQUE (project_id, version_number)
);
CREATE INDEX idx_proposals_project ON proposals(project_id);

-- 11. GUIDE ALLOCATIONS
CREATE TABLE guide_allocations (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    faculty_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    allocation_type VARCHAR(30) NOT NULL DEFAULT 'primary_guide' CHECK (allocation_type IN ('primary_guide', 'co_guide')),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'reassigned', 'released')),
    allocated_by_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    allocated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notes TEXT,
    CONSTRAINT uq_project_faculty_role UNIQUE (project_id, faculty_id, allocation_type)
);
CREATE INDEX idx_guide_alloc_faculty ON guide_allocations(faculty_id, status);

-- 12. MILESTONES
CREATE TABLE milestones (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    title VARCHAR(200) NOT NULL,
    description TEXT,
    due_date DATE NOT NULL,
    weightage_percent INT NOT NULL DEFAULT 0 CHECK (weightage_percent >= 0 AND weightage_percent <= 100),
    status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'in_progress', 'submitted', 'approved', 'delayed')),
    submitted_at TIMESTAMPTZ,
    submission_notes TEXT,
    created_by_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_milestones_project ON milestones(project_id);

-- 13. TASKS
CREATE TABLE tasks (
    id SERIAL PRIMARY KEY,
    milestone_id INT NOT NULL REFERENCES milestones(id) ON DELETE CASCADE,
    title VARCHAR(200) NOT NULL,
    description TEXT,
    assigned_to_user_id INT REFERENCES users(id) ON DELETE SET NULL,
    priority VARCHAR(20) NOT NULL DEFAULT 'medium' CHECK (priority IN ('low', 'medium', 'high', 'critical')),
    status VARCHAR(30) NOT NULL DEFAULT 'todo' CHECK (status IN ('todo', 'in_progress', 'review', 'done')),
    due_date DATE,
    created_by_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_tasks_milestone ON tasks(milestone_id);
CREATE INDEX idx_tasks_assigned_to ON tasks(assigned_to_user_id);

-- 14. DOCUMENTS
CREATE TABLE documents (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    title VARCHAR(200) NOT NULL,
    category VARCHAR(50) NOT NULL CHECK (category IN ('proposal_doc', 'srs', 'design_doc', 'source_code_archive', 'interim_report', 'final_thesis', 'presentation', 'other')),
    current_version INT NOT NULL DEFAULT 1,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_documents_project ON documents(project_id);

-- 15. DOCUMENT VERSIONS
CREATE TABLE document_versions (
    id SERIAL PRIMARY KEY,
    document_id INT NOT NULL REFERENCES documents(id) ON DELETE CASCADE,
    version_number INT NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    stored_filename VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    file_size_bytes BIGINT NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    change_summary TEXT,
    uploaded_by_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    uploaded_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_doc_version UNIQUE (document_id, version_number)
);
CREATE INDEX idx_doc_versions_doc_id ON document_versions(document_id);

-- 16. MEETINGS
CREATE TABLE meetings (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    guide_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    meeting_date TIMESTAMPTZ NOT NULL,
    agenda TEXT NOT NULL,
    summary TEXT,
    status VARCHAR(30) NOT NULL DEFAULT 'scheduled' CHECK (status IN ('scheduled', 'conducted', 'cancelled', 'rescheduled')),
    location_or_link VARCHAR(255),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_meetings_project ON meetings(project_id);
CREATE INDEX idx_meetings_guide ON meetings(guide_user_id);

-- 17. MEETING ACTIONS
CREATE TABLE meeting_actions (
    id SERIAL PRIMARY KEY,
    meeting_id INT NOT NULL REFERENCES meetings(id) ON DELETE CASCADE,
    action_item TEXT NOT NULL,
    assigned_to_user_id INT REFERENCES users(id) ON DELETE SET NULL,
    due_date DATE,
    status VARCHAR(20) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'completed', 'dropped')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_meeting_actions_meeting ON meeting_actions(meeting_id);

-- 18. FEEDBACK
CREATE TABLE feedback (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    faculty_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    feedback_type VARCHAR(50) NOT NULL DEFAULT 'general' CHECK (feedback_type IN ('general', 'milestone', 'code_review', 'proposal', 'report')),
    content TEXT NOT NULL,
    is_critical BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_feedback_project ON feedback(project_id);

-- 19. REVIEW ROUNDS
CREATE TABLE review_rounds (
    id SERIAL PRIMARY KEY,
    academic_cycle_id INT NOT NULL REFERENCES academic_cycles(id) ON DELETE RESTRICT,
    round_name VARCHAR(150) NOT NULL,
    round_number INT NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    max_total_marks NUMERIC(5,2) NOT NULL DEFAULT 100.00,
    status VARCHAR(30) NOT NULL DEFAULT 'scheduled' CHECK (status IN ('scheduled', 'in_progress', 'completed', 'cancelled')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_review_rounds_cycle ON review_rounds(academic_cycle_id);

-- 20. EVALUATION RUBRICS
CREATE TABLE evaluation_rubrics (
    id SERIAL PRIMARY KEY,
    review_round_id INT NOT NULL REFERENCES review_rounds(id) ON DELETE CASCADE,
    criterion_name VARCHAR(150) NOT NULL,
    description TEXT,
    max_marks NUMERIC(5,2) NOT NULL CHECK (max_marks > 0),
    display_order INT NOT NULL DEFAULT 1,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_evaluation_rubrics_round ON evaluation_rubrics(review_round_id);

-- 21. REVIEW ASSIGNMENTS
CREATE TABLE review_assignments (
    id SERIAL PRIMARY KEY,
    review_round_id INT NOT NULL REFERENCES review_rounds(id) ON DELETE CASCADE,
    project_id INT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    evaluator_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    scheduled_datetime TIMESTAMPTZ,
    venue VARCHAR(100),
    assigned_by_user_id INT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    status VARCHAR(30) NOT NULL DEFAULT 'assigned' CHECK (status IN ('assigned', 'completed', 'absent', 'rescheduled')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_round_project_evaluator UNIQUE (review_round_id, project_id, evaluator_user_id)
);
CREATE INDEX idx_review_assign_evaluator ON review_assignments(evaluator_user_id);
CREATE INDEX idx_review_assign_project ON review_assignments(project_id);

-- 22. EVALUATIONS
CREATE TABLE evaluations (
    id SERIAL PRIMARY KEY,
    review_assignment_id INT NOT NULL UNIQUE REFERENCES review_assignments(id) ON DELETE CASCADE,
    total_score NUMERIC(5,2) NOT NULL DEFAULT 0.00,
    strengths TEXT,
    weaknesses TEXT,
    recommendations TEXT,
    status VARCHAR(20) NOT NULL DEFAULT 'submitted' CHECK (status IN ('draft', 'submitted', 'finalized')),
    submitted_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 23. EVALUATION SCORES
CREATE TABLE evaluation_scores (
    id SERIAL PRIMARY KEY,
    evaluation_id INT NOT NULL REFERENCES evaluations(id) ON DELETE CASCADE,
    rubric_id INT NOT NULL REFERENCES evaluation_rubrics(id) ON DELETE RESTRICT,
    awarded_marks NUMERIC(5,2) NOT NULL CHECK (awarded_marks >= 0),
    remarks TEXT,
    CONSTRAINT uq_eval_rubric UNIQUE (evaluation_id, rubric_id)
);
CREATE INDEX idx_eval_scores_eval ON evaluation_scores(evaluation_id);

-- 24. NOTIFICATIONS
CREATE TABLE notifications (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    type VARCHAR(40) NOT NULL DEFAULT 'info' CHECK (type IN ('info', 'success', 'warning', 'danger', 'alert')),
    link_url VARCHAR(255),
    is_read BOOLEAN NOT NULL DEFAULT FALSE,
    read_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_notifications_user_unread ON notifications(user_id, is_read, created_at DESC);

-- 25. AUDIT LOGS
CREATE TABLE audit_logs (
    id SERIAL PRIMARY KEY,
    user_id INT REFERENCES users(id) ON DELETE SET NULL,
    ip_address VARCHAR(45),
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50),
    entity_id INT,
    details JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_audit_logs_user ON audit_logs(user_id);
CREATE INDEX idx_audit_logs_action ON audit_logs(action);
CREATE INDEX idx_audit_logs_created_at ON audit_logs(created_at DESC);
