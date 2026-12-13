-- =====================================================================
-- نظام التقارير الفنية - قاعدة البيانات (الإصدار 2، معتمد 2026-12-12)
-- الإصدار 1 محفوظ في database/archive/schema_v1.sql
-- يتطلب MySQL 8.0.16+ أو MariaDB 10.6+ (قبل 8.0.16 يتجاهل MySQL قيود CHECK بصمت)
-- التعديلات عن الإصدار 1 معلّمة بـ [R-xx] وتقابل أرقام البنود في docs/db-architecture-review.md
-- =====================================================================
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS reports_system
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE reports_system;

-- [R-18] جدول تتبّع الترحيلات: كل تعديل لاحق يكون ملف migrations/NNN_*.sql ويُسجَّل هنا
CREATE TABLE schema_migrations (
  version     VARCHAR(50) PRIMARY KEY,
  applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 1) المستخدمون
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name             VARCHAR(150) NOT NULL,
  username              VARCHAR(50)  NOT NULL UNIQUE,
  password_hash         VARCHAR(255) NOT NULL,
  role                  ENUM('engineer','supervisor','admin') NOT NULL DEFAULT 'engineer',
  job_title             VARCHAR(100) NULL,
  phone                 VARCHAR(20)  NULL,
  is_active             TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password  TINYINT(1)   NOT NULL DEFAULT 1,      -- [R-13]
  failed_logins         SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- [R-13]
  locked_until          DATETIME     NULL,
  password_changed_at   DATETIME     NULL,
  last_login_at         DATETIME     NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- [R-14] رموز تطبيق الجوال (يُخزَّن هاش الرمز فقط)
CREATE TABLE api_tokens (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       INT UNSIGNED NOT NULL,
  token_hash    CHAR(64) NOT NULL UNIQUE,
  device_name   VARCHAR(100) NULL,
  expires_at    DATETIME NOT NULL,
  last_used_at  DATETIME NULL,
  revoked_at    DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  KEY idx_user (user_id, revoked_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2) القوائم (لا حذف فعلي: التعطيل بـ is_active فقط) [R-12]
-- ---------------------------------------------------------------------
CREATE TABLE regions (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL UNIQUE,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE cities (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  region_id   SMALLINT UNSIGNED NOT NULL,
  name        VARCHAR(100) NOT NULL,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_city (region_id, name),
  FOREIGN KEY (region_id) REFERENCES regions(id)
) ENGINE=InnoDB;

CREATE TABLE departments (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL UNIQUE,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE sections (
  id             SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  department_id  SMALLINT UNSIGNED NOT NULL,
  name           VARCHAR(150) NOT NULL,
  sort_order     SMALLINT NOT NULL DEFAULT 0,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_section (department_id, name),
  UNIQUE KEY uq_section_dept (department_id, id),   -- [R-04]
  FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB;

CREATE TABLE fault_types (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL UNIQUE,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE visit_results (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL UNIQUE,
  is_no_fault TINYINT(1) NOT NULL DEFAULT 0,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3) الترقيم: سنة + تسلسل [R-01][R-02]
-- ---------------------------------------------------------------------
CREATE TABLE report_sequences (
  year     SMALLINT UNSIGNED PRIMARY KEY,
  last_no  INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
-- داخل نفس transaction الإرسال، وفقط إذا report_seq IS NULL (أول إرسال):
--   INSERT INTO report_sequences (year,last_no) VALUES (:year, LAST_INSERT_ID(1))
--     ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1);
--   UPDATE reports SET report_year=:year, report_seq=LAST_INSERT_ID(), status='submitted', ...
--     WHERE id=:id AND status='draft' AND version=:v;   -- 0 صفوف = تعارض، ROLLBACK
-- :year من PHP بتوقيت Asia/Riyadh.

-- ---------------------------------------------------------------------
-- 4) التقرير
-- ---------------------------------------------------------------------
CREATE TABLE reports (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid                 CHAR(36) NOT NULL UNIQUE,             -- [R-17]
  report_year          SMALLINT UNSIGNED NULL,               -- [R-01] NULL للمسودة
  report_seq           INT UNSIGNED NULL,
  report_no            VARCHAR(20) AS (                       -- [R-02] بلا قصّ بعد 9999
                         CASE WHEN report_seq IS NULL THEN NULL
                              ELSE CONCAT(report_year, '-',
                                     LPAD(report_seq, GREATEST(4, CHAR_LENGTH(report_seq)), '0'))
                         END) STORED,
  engineer_id          INT UNSIGNED NOT NULL,
  department_id        SMALLINT UNSIGNED NOT NULL,
  section_id           SMALLINT UNSIGNED NULL,
  city_id              SMALLINT UNSIGNED NOT NULL,
  location_details     VARCHAR(255) NULL,
  problem_description  TEXT NOT NULL,
  fault_type_id        SMALLINT UNSIGNED NULL,
  fault_type_other     VARCHAR(150) NULL,
  visit_result_id      SMALLINT UNSIGNED NULL,
  action_taken         TEXT NULL,
  arrived_at           DATETIME NULL,
  finished_at          DATETIME NULL,
  beneficiary_rep_name VARCHAR(150) NULL,
  beneficiary_rep_rank VARCHAR(50)  NULL,
  status               ENUM('draft','submitted','returned','approved','cancelled') NOT NULL DEFAULT 'draft', -- [R-07]
  version              INT UNSIGNED NOT NULL DEFAULT 1,      -- [R-05]
  first_submitted_at   DATETIME NULL,
  submitted_at         DATETIME NULL,
  reviewed_by          INT UNSIGNED NULL,
  reviewed_at          DATETIME NULL,
  supervisor_note      TEXT NULL,
  approved_snapshot    JSON NULL,                            -- [R-08]
  pdf_path             VARCHAR(255) NULL,                    -- [R-08]
  pdf_sha256           CHAR(64) NULL,
  deleted_at           DATETIME NULL,                        -- [R-09]
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  UNIQUE KEY uq_report_seq (report_year, report_seq),
  UNIQUE KEY uq_report_no (report_no),

  FOREIGN KEY (engineer_id)     REFERENCES users(id),
  FOREIGN KEY (reviewed_by)     REFERENCES users(id),
  FOREIGN KEY (department_id)   REFERENCES departments(id),
  FOREIGN KEY (department_id, section_id) REFERENCES sections(department_id, id), -- [R-04]
  FOREIGN KEY (city_id)         REFERENCES cities(id),
  FOREIGN KEY (fault_type_id)   REFERENCES fault_types(id),
  FOREIGN KEY (visit_result_id) REFERENCES visit_results(id),

  CONSTRAINT chk_number      CHECK ((status = 'draft') = (report_seq IS NULL)
                                    AND (report_year IS NULL) = (report_seq IS NULL)),   -- [R-01]
  CONSTRAINT chk_fault_one   CHECK (fault_type_id IS NULL OR fault_type_other IS NULL),  -- [R-03]
  CONSTRAINT chk_fault_text  CHECK (fault_type_other IS NULL OR CHAR_LENGTH(TRIM(fault_type_other)) > 0),
  CONSTRAINT chk_fault_req   CHECK (status = 'draft' OR fault_type_id IS NOT NULL OR fault_type_other IS NOT NULL),
  CONSTRAINT chk_submit_req  CHECK (status = 'draft' OR (visit_result_id IS NOT NULL
                                    AND arrived_at IS NOT NULL AND finished_at IS NOT NULL)), -- [R-06]
  CONSTRAINT chk_times       CHECK (finished_at IS NULL OR arrived_at IS NULL OR finished_at >= arrived_at),
  CONSTRAINT chk_reviewed    CHECK (status NOT IN ('approved','returned','cancelled')
                                    OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)), -- [R-05]
  CONSTRAINT chk_return_note CHECK (status <> 'returned' OR supervisor_note IS NOT NULL),
  CONSTRAINT chk_no_self     CHECK (reviewed_by IS NULL OR reviewed_by <> engineer_id),
  CONSTRAINT chk_submitted   CHECK (status = 'draft' OR submitted_at IS NOT NULL),
  CONSTRAINT chk_del_draft   CHECK (deleted_at IS NULL OR status = 'draft'),

  KEY idx_inbox       (status, submitted_at),            -- [R-17]
  KEY idx_engineer    (engineer_id, status, created_at),
  KEY idx_dept_visit  (department_id, arrived_at),
  KEY idx_visit       (arrived_at),
  KEY idx_fault       (fault_type_id)
) ENGINE=InnoDB;

-- [R-10] نسخة من محتوى التقرير عند كل إرسال
CREATE TABLE report_revisions (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id     INT UNSIGNED NOT NULL,
  revision_no   SMALLINT UNSIGNED NOT NULL,
  snapshot      JSON NOT NULL,
  created_by    INT UNSIGNED NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rev (report_id, revision_no),
  FOREIGN KEY (report_id)  REFERENCES reports(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- [R-11] المرفقات: بلا CASCADE، الحذف عبر الخدمة
CREATE TABLE report_attachments (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id      INT UNSIGNED NOT NULL,
  original_name  VARCHAR(255) NOT NULL,
  stored_path    VARCHAR(255) NOT NULL UNIQUE,
  mime_type      VARCHAR(100) NOT NULL,
  size_bytes     INT UNSIGNED NOT NULL,
  sha256         CHAR(64) NOT NULL,
  uploaded_by    INT UNSIGNED NOT NULL,
  uploaded_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at     DATETIME NULL,
  deleted_by     INT UNSIGNED NULL,
  FOREIGN KEY (report_id)   REFERENCES reports(id),
  FOREIGN KEY (uploaded_by) REFERENCES users(id),
  FOREIGN KEY (deleted_by)  REFERENCES users(id),
  KEY idx_report (report_id, deleted_at)
) ENGINE=InnoDB;

CREATE TABLE report_status_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id    INT UNSIGNED NOT NULL,
  from_status  ENUM('draft','submitted','returned','approved','cancelled') NULL,
  to_status    ENUM('draft','submitted','returned','approved','cancelled') NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  note         TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (user_id)   REFERENCES users(id),
  KEY idx_report (report_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE audit_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NULL,
  username    VARCHAR(50)  NULL,          -- [R-13] لمحاولات الدخول الفاشلة
  action      VARCHAR(50)  NOT NULL,
  entity      VARCHAR(50)  NULL,
  entity_id   INT UNSIGNED NULL,
  details     JSON NULL,
  ip_address  VARCHAR(45)  NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  KEY idx_entity (entity, entity_id),
  KEY idx_user (user_id, created_at),
  KEY idx_created (created_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5) الإحصاءات: المعتمد فقط، حسب تاريخ الزيارة [R-16]
-- ---------------------------------------------------------------------
CREATE VIEW v_other_faults AS
SELECT fault_type_other AS fault_text, COUNT(*) AS times, MAX(arrived_at) AS last_seen
FROM reports
WHERE status = 'approved' AND fault_type_other IS NOT NULL
GROUP BY fault_type_other;

CREATE VIEW v_monthly_by_department AS
SELECT DATE_FORMAT(r.arrived_at, '%Y-%m') AS month,
       d.id                                AS department_id,
       d.name                              AS department,
       COUNT(*)                            AS reports,
       SUM(vr.is_no_fault = 1)             AS no_fault,
       ROUND(AVG(TIMESTAMPDIFF(MINUTE, r.arrived_at, r.finished_at))) AS avg_minutes
FROM reports r
JOIN departments d        ON d.id = r.department_id
LEFT JOIN visit_results vr ON vr.id = r.visit_result_id
WHERE r.status = 'approved'
GROUP BY DATE_FORMAT(r.arrived_at, '%Y-%m'), d.id, d.name;

-- ---------------------------------------------------------------------
-- 6) بيانات أولية (بلا افتراض أرقام id) [R-18]
-- ---------------------------------------------------------------------
INSERT INTO regions (name) VALUES ('عسير');
INSERT INTO cities (region_id, name) SELECT id, 'أبها' FROM regions WHERE name = 'عسير';

INSERT INTO fault_types (name, sort_order) VALUES
  ('شبكة واتصال', 1), ('جهاز حاسب', 2), ('طابعة', 3),
  ('برنامج أو نظام', 4), ('كاميرات مراقبة', 5);

INSERT INTO visit_results (name, is_no_fault, sort_order) VALUES
  ('تم الإصلاح', 0, 1), ('لا يوجد عطل', 1, 2),
  ('يحتاج قطعة غيار', 0, 3), ('تحويل لجهة أخرى', 0, 4);

-- [R-13] حساب المدير الأول ينشئه scripts/install.php بهاش حقيقي و must_change_password = 1

INSERT INTO schema_migrations (version) VALUES ('000_baseline_v2');

-- ---------------------------------------------------------------------
-- 7) مستخدم التطبيق بأقل صلاحيات [R-13] (عند التثبيت)
-- ---------------------------------------------------------------------
-- CREATE USER 'reports_app'@'localhost' IDENTIFIED BY '...';
-- GRANT SELECT, INSERT, UPDATE ON reports_system.<كل جدول عادي> TO 'reports_app'@'localhost';
-- GRANT SELECT, INSERT ON reports_system.report_status_log TO 'reports_app'@'localhost';
-- GRANT SELECT, INSERT ON reports_system.report_revisions  TO 'reports_app'@'localhost';
-- GRANT SELECT, INSERT ON reports_system.audit_log         TO 'reports_app'@'localhost';
-- GRANT SELECT ON reports_system.v_other_faults           TO 'reports_app'@'localhost';
-- GRANT SELECT ON reports_system.v_monthly_by_department  TO 'reports_app'@'localhost';
-- لا DELETE ولا ALTER ولا DROP للتطبيق؛ الترحيلات بمستخدم منفصل.
