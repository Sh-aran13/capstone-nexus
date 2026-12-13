-- ============================================================================
-- Capstone Nexus - Demo Seed Data
-- Passwords for all demo accounts are hashed: "Password@123"
-- Password hash: $2y$12$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy
-- ============================================================================

-- 1. Insert Roles
INSERT INTO roles (id, name, display_name, description) VALUES
(1, 'admin', 'Administrator', 'Full institutional administration and system oversight'),
(2, 'coordinator', 'Project Coordinator', 'Departmental capstone workflow and review management'),
(3, 'faculty', 'Faculty Guide', 'Mentoring, milestone approval, and project progress supervision'),
(4, 'student', 'Student', 'Project execution, milestone submissions, and documentation'),
(5, 'evaluator', 'Project Evaluator', 'Independent review and rubric-based project scoring')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE roles_id_seq RESTART WITH 6;

-- 2. Insert Departments
INSERT INTO departments (id, code, name, description, head_of_department) VALUES
(1, 'CSE', 'Computer Science and Engineering', 'Department of Computer Science & Engineering', 'Dr. Sarah Jenkins'),
(2, 'ECE', 'Electronics and Communication Engineering', 'Department of Electronics & Communication', 'Dr. Robert Miller'),
(3, 'IT', 'Information Technology', 'Department of Information Technology', 'Dr. Elena Rostova')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE departments_id_seq RESTART WITH 4;

-- 3. Insert Academic Cycles
INSERT INTO academic_cycles (id, code, name, start_date, end_date, is_active, min_team_size, max_team_size) VALUES
(1, 'AY-2025-2026', 'Academic Year 2025 - 2026 (Final Year Capstone)', '2025-08-01', '2026-06-30', TRUE, 2, 4),
(2, 'AY-2024-2025', 'Academic Year 2024 - 2025 (Archive)', '2024-08-01', '2025-06-30', FALSE, 2, 4)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE academic_cycles_id_seq RESTART WITH 3;

-- 4. Insert Users (Password: Password@123 for all)
-- Password hash generated with password_hash('Password@123', PASSWORD_BCRYPT)
INSERT INTO users (id, role_id, email, password_hash, full_name, phone, status) VALUES
(1, 1, 'admin@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Prof. Arthur Pendelton', '+1 555-0100', 'active'),
(2, 2, 'coordinator@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Dr. Marcus Vance', '+1 555-0101', 'active'),
(3, 3, 'guide1@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Dr. Alistair Finch', '+1 555-0102', 'active'),
(4, 3, 'guide2@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Prof. Clara Higgins', '+1 555-0103', 'active'),
(5, 5, 'evaluator1@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Dr. Gregory Thorne', '+1 555-0104', 'active'),
(6, 4, 'student1@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Alex Mercer', '+1 555-0105', 'active'),
(7, 4, 'student2@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Bianca Chen', '+1 555-0106', 'active'),
(8, 4, 'student3@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Carlos Rodriguez', '+1 555-0107', 'active'),
(9, 4, 'student4@university.edu', '$2y$12$jNH8bB77K95KJ29pgwv4HeSYGWlqpqdM68h2wljrbB3vFasnEScEq', 'Devon Patel', '+1 555-0108', 'active')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE users_id_seq RESTART WITH 10;

-- 5. Insert Faculty Profiles
INSERT INTO faculty_profiles (user_id, employee_id, department_id, designation, specialization, max_teams_capacity) VALUES
(2, 'FAC-COORD-01', 1, 'Associate Professor & Coordinator', 'Distributed Systems & Software Engineering', 5),
(3, 'FAC-CSE-002', 1, 'Associate Professor', 'Machine Learning & Computer Vision', 4),
(4, 'FAC-CSE-003', 1, 'Assistant Professor', 'Cloud Computing & Cyber Security', 4),
(5, 'FAC-EXT-004', 1, 'Senior Evaluator & Professor', 'Data Science & Algorithm Design', 6)
ON CONFLICT (user_id) DO NOTHING;

-- 6. Insert Student Profiles
INSERT INTO student_profiles (user_id, roll_number, department_id, batch_year, cgpa) VALUES
(6, '2022-CSE-045', 1, 2026, 8.85),
(7, '2022-CSE-046', 1, 2026, 9.12),
(8, '2022-CSE-047', 1, 2026, 8.40),
(9, '2022-CSE-048', 1, 2026, 7.95)
ON CONFLICT (user_id) DO NOTHING;

-- 7. Insert Teams
INSERT INTO teams (id, team_code, team_name, academic_cycle_id, department_id, created_by_student_id, status) VALUES
(1, 'TM-2026-CSE-01', 'NeuralShield AI Team', 1, 1, 6, 'formed')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE teams_id_seq RESTART WITH 2;

-- 8. Insert Team Members
INSERT INTO team_members (id, team_id, student_id, role_in_team) VALUES
(1, 1, 6, 'leader'),
(2, 1, 7, 'member'),
(3, 1, 8, 'member')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE team_members_id_seq RESTART WITH 4;

-- 9. Insert Projects
INSERT INTO projects (id, project_code, team_id, academic_cycle_id, department_id, title, abstract, domain, status, final_submission_status) VALUES
(1, 'PRJ-2026-001', 1, 1, 1, 'NeuralShield: Autonomous Deepfake Detection and Content Integrity Verification System', 'An end-to-end framework leveraging spatial-temporal convolutional networks to identify synthetic media with multi-modal forensic analysis.', 'Artificial Intelligence & Security', 'in_progress', 'not_submitted')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE projects_id_seq RESTART WITH 2;

-- 10. Insert Proposals
INSERT INTO proposals (id, project_id, version_number, title, problem_statement, proposed_solution, methodology, expected_outcomes, technologies, status, reviewed_by_user_id, reviewer_comments, reviewed_at) VALUES
(1, 1, 1, 'NeuralShield: Autonomous Deepfake Detection and Content Integrity Verification System', 
 'Proiferation of manipulated hyper-realistic video content undermines digital evidence and public trust.',
 'Construct a multi-stream neural network integrating frequency spectrum analysis with optical flow consistency.',
 'Phase 1: Dataset curating; Phase 2: Model fine-tuning; Phase 3: High-throughput API service.',
 'Achieve >94% AUC on standard cross-dataset benchmarks with real-time inference latency under 150ms.',
 'Python, PyTorch, OpenCV, PostgreSQL, Docker, FastApi',
 'approved', 2, 'Well scoped proposal. Strong methodology and realistic timeline.', CURRENT_TIMESTAMP - INTERVAL '20 days')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE proposals_id_seq RESTART WITH 2;

-- 11. Insert Guide Allocations
INSERT INTO guide_allocations (id, project_id, faculty_id, allocation_type, status, allocated_by_user_id, allocated_at, notes) VALUES
(1, 1, 3, 'primary_guide', 'active', 2, CURRENT_TIMESTAMP - INTERVAL '18 days', 'Allocated based on ML and computer vision specialization.')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE guide_allocations_id_seq RESTART WITH 2;

-- 12. Insert Milestones
INSERT INTO milestones (id, project_id, title, description, due_date, weightage_percent, status, created_by_user_id) VALUES
(1, 1, 'M1: Literature Review & Dataset Pipeline', 'Complete comparative study and establish FF++ benchmark ingestion pipelines.', CURRENT_DATE - INTERVAL '5 days', 20, 'approved', 3),
(2, 1, 'M2: Core Neural Architecture Implementation', 'Train base spatiotemporal model and evaluate ROC-AUC curves.', CURRENT_DATE + INTERVAL '14 days', 30, 'in_progress', 3),
(3, 1, 'M3: Forensic Explanations & Web Interface', 'Generate Grad-CAM heatmaps and integrate full REST API demo.', CURRENT_DATE + INTERVAL '45 days', 25, 'pending', 3),
(4, 1, 'M4: Final Evaluation, Benchmarking & Defense', 'Complete comprehensive testing, thesis draft and defense rehearsal.', CURRENT_DATE + INTERVAL '75 days', 25, 'pending', 3)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE milestones_id_seq RESTART WITH 5;

-- 13. Insert Tasks
INSERT INTO tasks (id, milestone_id, title, description, assigned_to_user_id, priority, status, due_date, created_by_user_id) VALUES
(1, 1, 'Annotate Facial Landmarks Dataset', 'Run dlib pipeline across 2,000 video segments', 6, 'high', 'done', CURRENT_DATE - INTERVAL '10 days', 3),
(2, 1, 'Setup GPU Training Cluster', 'Configure PyTorch with CUDA 12.4 and Docker containers', 7, 'critical', 'done', CURRENT_DATE - INTERVAL '8 days', 3),
(3, 2, 'Implement Frequency Domain FFT Filter', 'Add discrete cosine transform analysis module', 6, 'high', 'in_progress', CURRENT_DATE + INTERVAL '5 days', 3),
(4, 2, 'Model Hyperparameter Tuning Script', 'Set up Optuna trials for learning rate scheduling', 8, 'medium', 'todo', CURRENT_DATE + INTERVAL '10 days', 3),
(5, 3, 'Design Heatmap Visualizer', 'Render localized artifact heatmaps on user interface', 7, 'medium', 'todo', CURRENT_DATE + INTERVAL '30 days', 3)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE tasks_id_seq RESTART WITH 6;

-- 14. Insert Documents
INSERT INTO documents (id, project_id, title, category, current_version) VALUES
(1, 1, 'System Requirements Specification (SRS)', 'srs', 1),
(2, 1, 'Phase 1 Architecture Design Document', 'design_doc', 1)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE documents_id_seq RESTART WITH 3;

-- 15. Insert Document Versions
INSERT INTO document_versions (id, document_id, version_number, original_filename, stored_filename, file_path, file_size_bytes, mime_type, change_summary, uploaded_by_user_id) VALUES
(1, 1, 1, 'NeuralShield_SRS_v1.0.pdf', 'demo_srs_doc_v1.pdf', 'storage/protected-uploads/demo_srs_doc_v1.pdf', 382410, 'application/pdf', 'Initial approved SRS draft including data flow diagrams.', 6),
(2, 2, 1, 'NeuralShield_Architecture_Design.pdf', 'demo_arch_v1.pdf', 'storage/protected-uploads/demo_arch_v1.pdf', 541920, 'application/pdf', 'System block diagram and tensor pipeline specification.', 7)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE document_versions_id_seq RESTART WITH 3;

-- 16. Insert Meetings
INSERT INTO meetings (id, project_id, guide_user_id, meeting_date, agenda, summary, status, location_or_link) VALUES
(1, 1, 3, CURRENT_TIMESTAMP - INTERVAL '7 days', 'Review Milestone 1 Deliverables and Dataset Preprocessing', 'Guide verified facial landmark alignment code. Team instructed to add frequency domain analysis.', 'conducted', 'Faculty Cabin 304 / Lab B'),
(2, 1, 3, CURRENT_TIMESTAMP + INTERVAL '3 days', 'Mid-Term Neural Network Loss Convergence Analysis', '', 'scheduled', 'Conference Room C')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE meetings_id_seq RESTART WITH 3;

-- 17. Insert Meeting Actions
INSERT INTO meeting_actions (id, meeting_id, action_item, assigned_to_user_id, due_date, status) VALUES
(1, 1, 'Benchmark FFT processing throughput per video second', 6, CURRENT_DATE + INTERVAL '4 days', 'open'),
(2, 1, 'Document ablation study protocol in project diary', 8, CURRENT_DATE + INTERVAL '2 days', 'completed')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE meeting_actions_id_seq RESTART WITH 3;

-- 18. Insert Feedback
INSERT INTO feedback (id, project_id, faculty_user_id, feedback_type, content, is_critical) VALUES
(1, 1, 3, 'milestone', 'Milestone 1 dataset benchmarks are comprehensive. Ensure model generalization tests include compression artifacts.', FALSE),
(2, 1, 3, 'code_review', 'PyTorch DataLoader needs prefetching pinned memory enabled to eliminate GPU starvation.', TRUE)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE feedback_id_seq RESTART WITH 3;

-- 19. Insert Review Rounds
INSERT INTO review_rounds (id, academic_cycle_id, round_name, round_number, start_date, end_date, max_total_marks, status) VALUES
(1, 1, 'Review 1: Proposal & Architectural Feasibility', 1, CURRENT_DATE - INTERVAL '15 days', CURRENT_DATE - INTERVAL '5 days', 50.00, 'completed'),
(2, 1, 'Review 2: Mid-Term Implementation & Progress', 2, CURRENT_DATE + INTERVAL '10 days', CURRENT_DATE + INTERVAL '20 days', 50.00, 'scheduled')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE review_rounds_id_seq RESTART WITH 3;

-- 20. Insert Evaluation Rubrics
INSERT INTO evaluation_rubrics (id, review_round_id, criterion_name, description, max_marks, display_order) VALUES
(1, 1, 'Problem Definition & Literature Depth', 'Clarity of research gap and comparative state of the art', 15.00, 1),
(2, 1, 'Technical Methodology & Architecture', 'Soundness of mathematical model and software design', 20.00, 2),
(3, 1, 'Presentation & Defense', 'Q&A performance, individual contribution clarity', 15.00, 3),
(4, 2, 'Algorithm Implementation & Code Quality', 'Execution of core modules, unit testing, git commits', 25.00, 1),
(5, 2, 'Experimental Results & Verification', 'Demonstration of working inference pipeline and metrics', 25.00, 2)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE evaluation_rubrics_id_seq RESTART WITH 6;

-- 21. Insert Review Assignments
INSERT INTO review_assignments (id, review_round_id, project_id, evaluator_user_id, scheduled_datetime, venue, assigned_by_user_id, status) VALUES
(1, 1, 1, 5, CURRENT_TIMESTAMP - INTERVAL '8 days', 'Lab 4 / Smart Board', 2, 'completed'),
(2, 2, 1, 5, CURRENT_TIMESTAMP + INTERVAL '12 days', 'Seminar Hall 2', 2, 'assigned')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE review_assignments_id_seq RESTART WITH 3;

-- 22. Insert Evaluation
INSERT INTO evaluations (id, review_assignment_id, total_score, strengths, weaknesses, recommendations, status, submitted_at) VALUES
(1, 1, 45.50, 'Thorough literature synthesis and solid understanding of spatial vs temporal video artifacts.', 'Dataset imbalance between manipulated and pristine videos needs explicit normalization.', 'Implement focal loss or class-balanced sampling during training.', 'submitted', CURRENT_TIMESTAMP - INTERVAL '8 days')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE evaluations_id_seq RESTART WITH 2;

-- 23. Insert Evaluation Scores
INSERT INTO evaluation_scores (id, evaluation_id, rubric_id, awarded_marks, remarks) VALUES
(1, 1, 1, 14.50, 'Excellent survey of IEEE and CVPR 2024 papers.'),
(2, 1, 2, 18.00, 'Methodology is scientifically rigorous.'),
(3, 1, 3, 13.00, 'Good responses across all team members.')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE evaluation_scores_id_seq RESTART WITH 4;

-- 24. Insert Notifications
INSERT INTO notifications (id, user_id, title, message, type, link_url, is_read) VALUES
(1, 6, 'Proposal Approved', 'Your capstone proposal has been officially approved by the coordinator.', 'success', 'student/workspace.php', FALSE),
(2, 6, 'Guide Assigned', 'Dr. Alistair Finch has been assigned as your primary faculty mentor.', 'info', 'student/workspace.php', FALSE),
(3, 3, 'New Project Allocation', 'You have been allocated project NeuralShield (TM-2026-CSE-01).', 'info', 'faculty/projects.php', FALSE),
(4, 2, 'Review 1 Completed', 'Evaluator Dr. Gregory Thorne submitted scores for NeuralShield.', 'success', 'coordinator/reports.php', TRUE)
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE notifications_id_seq RESTART WITH 5;

-- 25. Insert Audit Logs
INSERT INTO audit_logs (id, user_id, ip_address, action, entity_type, entity_id, details) VALUES
(1, 1, '127.0.0.1', 'SYSTEM_INITIALIZED', 'system', 1, '{"status": "Database provisioned and seeded successfully"}'),
(2, 2, '127.0.0.1', 'PROPOSAL_APPROVED', 'proposals', 1, '{"project_id": 1, "approved_by": "Dr. Marcus Vance"}'),
(3, 2, '127.0.0.1', 'GUIDE_ALLOCATED', 'guide_allocations', 1, '{"faculty_id": 3, "project_id": 1}')
ON CONFLICT (id) DO NOTHING;
ALTER SEQUENCE audit_logs_id_seq RESTART WITH 4;
