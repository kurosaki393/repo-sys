-- =====================================================================
-- نظام التقارير الفنية - قاعدة البيانات (الإصدار 3، 2026-12-12)
-- مبني على إجابات صاحب المشروع: فريق ميداني، اعتماد مدير الإدارة/مدراء الشعب،
-- توقيع إلكتروني على الشاشة، صور، أنواع تقارير (صيانة/حصر/محضر شخوص)،
-- ربط بأرقام البلاغات، وإلغاء التوقيع والاعتماد عند أي تعديل.
-- الإصدارات السابقة: database/archive/schema_v1.sql و schema_v2.sql
-- إصلاحات المراجعة [R-xx] من الإصدار 2 باقية. الجديد معلّم بـ [V3-x].
-- يتطلب MySQL 8.0.16+ أو MariaDB 10.6+ (قيود CHECK والـ Triggers)
-- =====================================================================
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS reports_system
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE reports_system;

-- [R-18]
CREATE TABLE schema_migrations (
  version     VARCHAR(50) PRIMARY KEY,
  applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 1) الهيكل الداخلي: الإدارة وشعبها ومدراؤها [V3-2]
--    (منفصل عن الجهات المستفيدة في القسم 3)
-- ---------------------------------------------------------------------
CREATE TABLE org_units (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id   SMALLINT UNSIGNED NULL,                 -- NULL = الإدارة، غير NULL = شعبة تتبعها
  unit_type   ENUM('department','section') NOT NULL,
  name        VARCHAR(150) NOT NULL,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_unit (parent_id, name),
  FOREIGN KEY (parent_id) REFERENCES org_units(id),
  CONSTRAINT chk_unit_level CHECK ((unit_type = 'department') = (parent_id IS NULL))
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2) المستخدمون والأفراد [V3-1]
--    كل فرد يطلع للمواقع له سجل هنا، حتى لو لا يدخل النظام (can_login = 0)
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name             VARCHAR(150) NOT NULL,
  employee_no           VARCHAR(30)  NULL UNIQUE,             -- الرقم الوظيفي/العسكري
  staff_category        ENUM('military','technician','engineer','other') NOT NULL,
  military_rank         VARCHAR(50)  NULL,                    -- للعسكري (وهو فني أيضاً)
  job_title             VARCHAR(100) NULL,
  org_unit_id           SMALLINT UNSIGNED NULL,               -- شعبته
  phone                 VARCHAR(20)  NULL,
  is_admin              TINYINT(1)   NOT NULL DEFAULT 0,      -- مدير النظام (القوائم، المستخدمين، إعادة الفتح)
  can_login             TINYINT(1)   NOT NULL DEFAULT 1,
  username              VARCHAR(50)  NULL UNIQUE,
  password_hash         VARCHAR(255) NULL,
  is_active             TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password  TINYINT(1)   NOT NULL DEFAULT 1,      -- [R-13]
  failed_logins         SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- [R-13]
  locked_until          DATETIME     NULL,
  password_changed_at   DATETIME     NULL,
  last_login_at         DATETIME     NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (org_unit_id) REFERENCES org_units(id),
  CONSTRAINT chk_login   CHECK (can_login = 0 OR (username IS NOT NULL AND password_hash IS NOT NULL)),
  CONSTRAINT chk_admin   CHECK (is_admin = 0 OR can_login = 1),
  CONSTRAINT chk_rank    CHECK (staff_category <> 'military' OR military_rank IS NOT NULL)
) ENGINE=InnoDB;

-- [V3-2] صاحب الصلاحية: مدير الإدارة يعتمد كل تقارير شعبها، ومدير الشعبة يعتمد تقارير شعبته.
-- أكثر من مدير للوحدة مسموح (نائب/مكلّف) فيُحلّ غياب المعتمد.
CREATE TABLE org_unit_managers (
  org_unit_id  SMALLINT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  is_deputy    TINYINT(1) NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (org_unit_id, user_id),
  KEY idx_user (user_id),
  FOREIGN KEY (org_unit_id) REFERENCES org_units(id),
  FOREIGN KEY (user_id)     REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3) القوائم (لا حذف فعلي: التعطيل بـ is_active) [R-12]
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

-- الجهة المستفيدة (كانت departments/sections في الإصدار 2، أُعيدت تسميتها كي لا تختلط بالشعب الداخلية)
CREATE TABLE beneficiary_departments (
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL UNIQUE,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE beneficiary_sections (
  id             SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  department_id  SMALLINT UNSIGNED NOT NULL,
  name           VARCHAR(150) NOT NULL,
  sort_order     SMALLINT NOT NULL DEFAULT 0,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_section (department_id, name),
  UNIQUE KEY uq_section_dept (department_id, id),   -- [R-04]
  FOREIGN KEY (department_id) REFERENCES beneficiary_departments(id)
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
-- 4) الترقيم: سلسلة + سنة [R-01][R-02]، تُستخدم للتقارير ('report') وللبلاغات الداخلية ('ticket')
-- ---------------------------------------------------------------------
CREATE TABLE number_sequences (
  seq_name  VARCHAR(20) NOT NULL,
  year      SMALLINT UNSIGNED NOT NULL,
  last_no   INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_name, year)
) ENGINE=InnoDB;
-- داخل transaction الإرسال وفقط إذا report_seq IS NULL:
--   INSERT INTO number_sequences (seq_name,year,last_no) VALUES ('report', :year, LAST_INSERT_ID(1))
--     ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1);
-- :year من PHP بتوقيت Asia/Riyadh [R-15]

-- ---------------------------------------------------------------------
-- 5) البلاغات [V3-5]
--    الرقم يُدخل يدوياً كما هو (أو يُستورد من ملف)، أو يولّده النظام إذا لم يكن للزيارة بلاغ.
-- ---------------------------------------------------------------------
CREATE TABLE tickets (
  id                        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_no                 VARCHAR(30) NOT NULL UNIQUE,     -- كما هو في المصدر، بعد إزالة المسافات
  source                    ENUM('manual','import','internal') NOT NULL,
  beneficiary_department_id SMALLINT UNSIGNED NULL,
  city_id                   SMALLINT UNSIGNED NULL,
  subject                   VARCHAR(255) NULL,
  opened_at                 DATETIME NULL,
  status                    ENUM('open','closed') NOT NULL DEFAULT 'open',
  closed_at                 DATETIME NULL,
  created_by                INT UNSIGNED NOT NULL,
  created_at                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (beneficiary_department_id) REFERENCES beneficiary_departments(id),
  FOREIGN KEY (city_id)    REFERENCES cities(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT chk_ticket_no     CHECK (CHAR_LENGTH(TRIM(ticket_no)) > 0),
  CONSTRAINT chk_ticket_closed CHECK ((status = 'closed') = (closed_at IS NOT NULL)),
  KEY idx_status (status, opened_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6) التقرير (صيانة / حصر / محضر شخوص) [V3-5]
-- ---------------------------------------------------------------------
CREATE TABLE reports (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid                 CHAR(36) NOT NULL UNIQUE,             -- [R-17] يولّده الجهاز: يمنع التكرار عند المزامنة [V3-7]
  report_type          ENUM('maintenance','inventory','site_visit') NOT NULL,
  report_year          SMALLINT UNSIGNED NULL,               -- [R-01] NULL للمسودة
  report_seq           INT UNSIGNED NULL,
  report_no            VARCHAR(20) AS (
                         CASE WHEN report_seq IS NULL THEN NULL
                              ELSE CONCAT(report_year, '-',
                                     LPAD(report_seq, GREATEST(4, CHAR_LENGTH(report_seq)), '0'))
                         END) STORED,
  created_by           INT UNSIGNED NOT NULL,                -- قائد الفريق/كاتب التقرير، وهو صاحبه
  org_unit_id          SMALLINT UNSIGNED NOT NULL,           -- [V3-2] الشعبة المسؤولة: تحدد من يعتمد
  beneficiary_department_id SMALLINT UNSIGNED NOT NULL,
  beneficiary_section_id    SMALLINT UNSIGNED NULL,
  city_id              SMALLINT UNSIGNED NOT NULL,
  location_details     VARCHAR(255) NULL,
  description          TEXT NOT NULL,                        -- وصف المشكلة / نص المحضر / ملاحظات الحصر
  fault_type_id        SMALLINT UNSIGNED NULL,               -- للصيانة فقط
  fault_type_other     VARCHAR(150) NULL,
  visit_result_id      SMALLINT UNSIGNED NULL,               -- للصيانة فقط
  action_taken         TEXT NULL,
  arrived_at           DATETIME NULL,
  finished_at          DATETIME NULL,
  beneficiary_rep_name VARCHAR(150) NULL,
  beneficiary_rep_rank VARCHAR(50)  NULL,
  rep_signature_waived_reason VARCHAR(255) NULL,             -- [V3-3] إذا تعذّر توقيع المندوب
  content_hash         CHAR(64) NULL,                        -- [V3-6] بصمة المحتوى الحالي (تحسبها ContentHasher)
  status               ENUM('draft','submitted','returned','approved','cancelled') NOT NULL DEFAULT 'draft',
  version              INT UNSIGNED NOT NULL DEFAULT 1,      -- [R-05]
  first_submitted_at   DATETIME NULL,
  submitted_at         DATETIME NULL,
  reviewed_by          INT UNSIGNED NULL,                    -- آخر من اعتمد/أعاد/ألغى/أعاد الفتح
  reviewed_at          DATETIME NULL,
  review_note          TEXT NULL,
  device_created_at    DATETIME NULL,                        -- [V3-7] وقت الإنشاء على الجهاز (دون اتصال)
  deleted_at           DATETIME NULL,                        -- [R-09]
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  UNIQUE KEY uq_report_seq (report_year, report_seq),
  UNIQUE KEY uq_report_no (report_no),

  FOREIGN KEY (created_by)      REFERENCES users(id),
  FOREIGN KEY (reviewed_by)     REFERENCES users(id),
  FOREIGN KEY (org_unit_id)     REFERENCES org_units(id),
  FOREIGN KEY (beneficiary_department_id) REFERENCES beneficiary_departments(id),
  FOREIGN KEY (beneficiary_department_id, beneficiary_section_id)
                                REFERENCES beneficiary_sections(department_id, id), -- [R-04]
  FOREIGN KEY (city_id)         REFERENCES cities(id),
  FOREIGN KEY (fault_type_id)   REFERENCES fault_types(id),
  FOREIGN KEY (visit_result_id) REFERENCES visit_results(id),

  CONSTRAINT chk_number      CHECK ((status = 'draft') = (report_seq IS NULL)
                                    AND (report_year IS NULL) = (report_seq IS NULL)),   -- [R-01]
  CONSTRAINT chk_fault_one   CHECK (fault_type_id IS NULL OR fault_type_other IS NULL),  -- [R-03]
  CONSTRAINT chk_fault_text  CHECK (fault_type_other IS NULL OR CHAR_LENGTH(TRIM(fault_type_other)) > 0),
  CONSTRAINT chk_maint_only  CHECK (report_type = 'maintenance'
                                    OR (fault_type_id IS NULL AND fault_type_other IS NULL AND visit_result_id IS NULL)),
  CONSTRAINT chk_maint_req   CHECK (report_type <> 'maintenance' OR status = 'draft'
                                    OR ((fault_type_id IS NOT NULL OR fault_type_other IS NOT NULL)
                                        AND visit_result_id IS NOT NULL)),             -- [R-06]
  CONSTRAINT chk_submit_req  CHECK (status = 'draft' OR (arrived_at IS NOT NULL AND finished_at IS NOT NULL
                                    AND content_hash IS NOT NULL)),
  CONSTRAINT chk_times       CHECK (finished_at IS NULL OR arrived_at IS NULL OR finished_at >= arrived_at),
  CONSTRAINT chk_reviewed    CHECK (status NOT IN ('approved','returned','cancelled')
                                    OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)), -- [R-05]
  CONSTRAINT chk_return_note CHECK (status NOT IN ('returned','cancelled') OR review_note IS NOT NULL),
  CONSTRAINT chk_no_self     CHECK (reviewed_by IS NULL OR reviewed_by <> created_by),
  CONSTRAINT chk_submitted   CHECK (status = 'draft' OR submitted_at IS NOT NULL),
  CONSTRAINT chk_del_draft   CHECK (deleted_at IS NULL OR status = 'draft'),

  KEY idx_inbox       (org_unit_id, status, submitted_at),   -- [V3-2] وارد المعتمد حسب الشعبة
  KEY idx_creator     (created_by, status, created_at),
  KEY idx_dept_visit  (beneficiary_department_id, arrived_at),
  KEY idx_visit       (report_type, arrived_at),
  KEY idx_fault       (fault_type_id)
) ENGINE=InnoDB;

-- [V3-1] فريق الزيارة (4-5 أفراد أحياناً). الرتبة والفئة تُنسخ لحظة الزيارة لأنها قد تتغير لاحقاً.
CREATE TABLE report_participants (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id        INT UNSIGNED NOT NULL,
  user_id          INT UNSIGNED NULL,                        -- فرد مسجّل
  external_name    VARCHAR(150) NULL,                        -- أو شخص من خارج النظام (مقاول مثلاً)
  staff_category   ENUM('military','technician','engineer','other') NOT NULL,
  military_rank    VARCHAR(50) NULL,
  is_lead          TINYINT(1) NOT NULL DEFAULT 0,
  removed_at       DATETIME NULL,                            -- لا حذف فعلي لأن التوقيعات تشير إليه
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member (report_id, user_id),                 -- إعادة إضافة المحذوف = removed_at = NULL
  UNIQUE KEY uq_part_report (report_id, id),
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (user_id)   REFERENCES users(id),
  CONSTRAINT chk_part_who CHECK ((user_id IS NULL) <> (external_name IS NULL))
) ENGINE=InnoDB;

-- [V3-5] بنود الحصر (والقطع المستبدلة في الصيانة إن احتيج)
CREATE TABLE report_items (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id       INT UNSIGNED NOT NULL,
  line_no         SMALLINT UNSIGNED NOT NULL,
  item_name       VARCHAR(150) NOT NULL,
  brand_model     VARCHAR(150) NULL,
  serial_no       VARCHAR(100) NULL,
  asset_tag       VARCHAR(50)  NULL,
  quantity        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  item_condition  ENUM('working','faulty','scrap','unknown') NOT NULL DEFAULT 'unknown',
  notes           VARCHAR(255) NULL,
  UNIQUE KEY uq_line (report_id, line_no),
  FOREIGN KEY (report_id) REFERENCES reports(id),
  KEY idx_serial (serial_no),
  CONSTRAINT chk_qty CHECK (quantity > 0)
) ENGINE=InnoDB;

-- [V3-5] التقرير قد يغطي أكثر من بلاغ، والبلاغ قد يحتاج أكثر من زيارة
CREATE TABLE report_tickets (
  report_id  INT UNSIGNED NOT NULL,
  ticket_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (report_id, ticket_id),
  KEY idx_ticket (ticket_id),
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (ticket_id) REFERENCES tickets(id)
) ENGINE=InnoDB;

-- [R-11][V3-4] الصور والمرفقات. بصمتها sha256 تدخل في بصمة التقرير، فتبديل صورة يُسقط التوقيعات.
CREATE TABLE report_attachments (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id      INT UNSIGNED NOT NULL,
  client_uuid    CHAR(36) NOT NULL UNIQUE,                   -- [V3-7] رفع متكرر من الجوال لا يكرر الملف
  kind           ENUM('photo','document') NOT NULL DEFAULT 'photo',
  caption        VARCHAR(255) NULL,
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

-- [V3-3][V3-6] التوقيعات المرسومة على الشاشة.
-- كل توقيع مربوط ببصمة المحتوى الذي وُقّع عليه (content_hash).
-- التوقيع صالح فقط إذا: invalidated_at IS NULL و content_hash = reports.content_hash.
-- أي تعديل يضع invalidated_at لكل التوقيعات (تختفي من الشاشة وتبقى في السجل للتدقيق).
CREATE TABLE report_signatures (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id           INT UNSIGNED NOT NULL,
  client_uuid         CHAR(36) NOT NULL UNIQUE,
  signer_type         ENUM('participant','beneficiary_rep') NOT NULL,
  participant_id      INT UNSIGNED NULL,
  signer_name         VARCHAR(150) NOT NULL,                 -- كما ظهر لحظة التوقيع
  signer_rank         VARCHAR(50)  NULL,
  image_png           MEDIUMBLOB NOT NULL,                   -- صورة التوقيع (عادة 5-30 كيلوبايت)
  image_sha256        CHAR(64) NOT NULL,
  content_hash        CHAR(64) NOT NULL,                     -- بصمة التقرير التي وُقّع عليها
  captured_by         INT UNSIGNED NOT NULL,                 -- صاحب الجهاز/الجلسة التي التُقط فيها
  signed_at           DATETIME NOT NULL,
  ip_address          VARCHAR(45) NULL,
  invalidated_at      DATETIME NULL,
  invalidated_reason  VARCHAR(255) NULL,
  active_participant  INT UNSIGNED AS (IF(invalidated_at IS NULL, participant_id, NULL)) STORED,
  active_rep_report   INT UNSIGNED AS (IF(invalidated_at IS NULL AND signer_type = 'beneficiary_rep',
                                         report_id, NULL)) STORED,
  UNIQUE KEY uq_active_participant (active_participant),     -- توقيع فعّال واحد لكل فرد
  UNIQUE KEY uq_active_rep (active_rep_report),              -- وتوقيع فعّال واحد للمندوب
  FOREIGN KEY (report_id)   REFERENCES reports(id),
  FOREIGN KEY (report_id, participant_id) REFERENCES report_participants(report_id, id),
  FOREIGN KEY (captured_by) REFERENCES users(id),
  KEY idx_report (report_id, invalidated_at),
  CONSTRAINT chk_sig_who CHECK ((signer_type = 'participant') = (participant_id IS NOT NULL)),
  CONSTRAINT chk_sig_inv CHECK ((invalidated_at IS NULL) = (invalidated_reason IS NULL))
) ENGINE=InnoDB;

-- [V3-6][R-08] الاعتماد: سجل إضافة فقط. لقطة كاملة + بصمتها = النسخة الرسمية.
-- PDF يُولَّد عند الطلب من اللقطة (اختياري)، فلا يُخزَّن.
-- الاعتماد الحالي = آخر صف هنا عندما reports.status = 'approved'.
CREATE TABLE report_approvals (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id       INT UNSIGNED NOT NULL,
  report_version  INT UNSIGNED NOT NULL,
  approved_by     INT UNSIGNED NOT NULL,
  approved_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  content_hash    CHAR(64) NOT NULL,                         -- يساوي reports.content_hash لحظة الاعتماد
  snapshot        JSON NOT NULL,                             -- المحتوى + الفريق + البنود + البلاغات + بصمات الصور والتوقيعات
  snapshot_sha256 CHAR(64) NOT NULL,
  UNIQUE KEY uq_appr (report_id, report_version),
  FOREIGN KEY (report_id)   REFERENCES reports(id),
  FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- [R-10] نسخة عند كل إرسال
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

CREATE TABLE report_status_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id    INT UNSIGNED NOT NULL,
  action       ENUM('submit','approve','return','cancel','reopen') NOT NULL,   -- [V3-6] reopen = إعادة فتح المعتمد
  from_status  ENUM('draft','submitted','returned','approved','cancelled') NOT NULL,
  to_status    ENUM('draft','submitted','returned','approved','cancelled') NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  note         TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (user_id)   REFERENCES users(id),
  KEY idx_report (report_id, created_at),
  CONSTRAINT chk_reopen_note CHECK (action NOT IN ('reopen','return','cancel') OR note IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE audit_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NULL,
  username    VARCHAR(50)  NULL,          -- [R-13]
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
-- 7) حماية من التزوير على مستوى القاعدة [V3-6]
--    القاعدة: أي تعديل على الفريق/البنود/البلاغات/المرفقات/التوقيعات يجب أن يحدّث
--    reports (version + 1 و content_hash) في نفس الـ transaction. والتقرير المعتمد
--    لا يقبل أي UPDATE إلا انتقال الحالة نفسه، فيفشل أي تعديل تابع تلقائياً.
--    إعادة الفتح (للمدير فقط) تنقله إلى returned ثم يصبح قابلاً للتعديل.
-- ---------------------------------------------------------------------
DELIMITER //

CREATE TRIGGER trg_reports_lock_approved BEFORE UPDATE ON reports
FOR EACH ROW
BEGIN
  IF OLD.status IN ('approved','cancelled') AND NEW.status = OLD.status THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report is approved/cancelled: reopen it first';
  END IF;
  IF OLD.status = 'approved' AND NEW.status <> 'returned' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved report can only be reopened (to returned)';
  END IF;
  IF OLD.status = 'approved' AND NOT (NEW.content_hash <=> OLD.content_hash) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Content cannot change in the reopen step itself';
  END IF;
  IF OLD.report_seq IS NOT NULL AND NOT (NEW.report_seq <=> OLD.report_seq
                                         AND NEW.report_year <=> OLD.report_year) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report number is permanent';
  END IF;
END//

CREATE TRIGGER trg_approvals_no_update BEFORE UPDATE ON report_approvals
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approvals are append-only';
END//

CREATE TRIGGER trg_approvals_no_delete BEFORE DELETE ON report_approvals
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approvals are append-only';
END//

CREATE TRIGGER trg_signatures_only_invalidate BEFORE UPDATE ON report_signatures
FOR EACH ROW
BEGIN
  IF OLD.invalidated_at IS NOT NULL
     OR NEW.image_png <> OLD.image_png OR NEW.image_sha256 <> OLD.image_sha256
     OR NEW.content_hash <> OLD.content_hash OR NEW.signer_name <> OLD.signer_name
     OR NOT (NEW.signer_rank <=> OLD.signer_rank) OR NEW.signed_at <> OLD.signed_at
     OR NOT (NEW.participant_id <=> OLD.participant_id) OR NEW.report_id <> OLD.report_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Signatures can only be invalidated, never edited';
  END IF;
END//

CREATE TRIGGER trg_signatures_no_delete BEFORE DELETE ON report_signatures
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Signatures cannot be deleted';
END//

DELIMITER ;

-- ---------------------------------------------------------------------
-- 8) الإحصاءات: المعتمد فقط، حسب تاريخ الزيارة [R-16]
-- ---------------------------------------------------------------------
CREATE VIEW v_other_faults AS
SELECT fault_type_other AS fault_text, COUNT(*) AS times, MAX(arrived_at) AS last_seen
FROM reports
WHERE status = 'approved' AND fault_type_other IS NOT NULL
GROUP BY fault_type_other;

CREATE VIEW v_monthly_by_department AS
SELECT DATE_FORMAT(r.arrived_at, '%Y-%m') AS month,
       r.report_type                       AS report_type,
       d.id                                AS beneficiary_department_id,
       d.name                              AS beneficiary_department,
       COUNT(*)                            AS reports,
       SUM(vr.is_no_fault = 1)             AS no_fault,
       ROUND(AVG(TIMESTAMPDIFF(MINUTE, r.arrived_at, r.finished_at))) AS avg_minutes
FROM reports r
JOIN beneficiary_departments d ON d.id = r.beneficiary_department_id
LEFT JOIN visit_results vr     ON vr.id = r.visit_result_id
WHERE r.status = 'approved'
GROUP BY DATE_FORMAT(r.arrived_at, '%Y-%m'), r.report_type, d.id, d.name;

-- [V3-2] عدد التقارير حسب الشعبة الداخلية (لمدير الإدارة)
CREATE VIEW v_monthly_by_unit AS
SELECT DATE_FORMAT(r.arrived_at, '%Y-%m') AS month,
       u.id AS org_unit_id, u.name AS org_unit, r.report_type,
       COUNT(*) AS reports
FROM reports r
JOIN org_units u ON u.id = r.org_unit_id
WHERE r.status = 'approved'
GROUP BY DATE_FORMAT(r.arrived_at, '%Y-%m'), u.id, u.name, r.report_type;

-- ---------------------------------------------------------------------
-- 9) بيانات أولية (بلا افتراض أرقام id) [R-18]
-- ---------------------------------------------------------------------
INSERT INTO regions (name) VALUES ('عسير');
INSERT INTO cities (region_id, name) SELECT id, 'أبها' FROM regions WHERE name = 'عسير';

INSERT INTO fault_types (name, sort_order) VALUES
  ('شبكة واتصال', 1), ('جهاز حاسب', 2), ('طابعة', 3),
  ('برنامج أو نظام', 4), ('كاميرات مراقبة', 5);

INSERT INTO visit_results (name, is_no_fault, sort_order) VALUES
  ('تم الإصلاح', 0, 1), ('لا يوجد عطل', 1, 2),
  ('يحتاج قطعة غيار', 0, 3), ('تحويل لجهة أخرى', 0, 4);

-- الإدارة والشعب وحساب المدير الأول ينشئها scripts/install.php [R-13]

INSERT INTO schema_migrations (version) VALUES ('000_baseline_v3');

-- ---------------------------------------------------------------------
-- 10) مستخدم التطبيق بأقل صلاحيات [R-13]
-- ---------------------------------------------------------------------
-- CREATE USER 'reports_app'@'localhost' IDENTIFIED BY '...';
-- GRANT SELECT, INSERT, UPDATE ON reports_system.* TO 'reports_app'@'localhost';
-- GRANT DELETE ON reports_system.report_items   TO 'reports_app'@'localhost';   -- تعديل المسودة
-- GRANT DELETE ON reports_system.report_tickets TO 'reports_app'@'localhost';
-- REVOKE UPDATE ON report_status_log, report_revisions, report_approvals, audit_log (أو امنحها SELECT, INSERT فقط)
-- لا ALTER ولا DROP ولا TRIGGER للتطبيق؛ الترحيلات بمستخدم منفصل.
