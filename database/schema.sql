-- =====================================================================
-- نظام التقارير الفنية - قاعدة البيانات (الإصدار 6، مبدئي، 2026-12-12)
-- [V5] الاعتماد على مرحلتين: مدير الشعبة ثم مدير الإدارة
-- [V6] مدير الشعبة يرسل التقارير المعتمدة للإدارة في دفعات: أسبوعياً أو شهرياً أو يدوياً،
--      والتقرير الذي يرجعه مدير الإدارة يعود لمدير الشعبة (لا للموظف مباشرة)
--      موعد الإرسال موحّد لكل الشعب (جدول settings)
-- مبني على إجابات صاحب المشروع: فريق ميداني (أسماء ورتب)، اعتماد مدير الإدارة/مدراء الشعب،
-- لا توقيع مرسوم: التقرير مقيّد على حساب المرسل (الحساب + الوقت + بصمة المحتوى)،
-- صور، أنواع تقارير (صيانة/حصر/محضر شخوص)، ربط بأرقام البلاغات،
-- والتقرير المعتمد مقفل، وأي تعديل بعده يلغي الاعتماد (إعادة فتح من الأدمن فقط).
-- واجهة: تطبيق ويب متجاوب (جوال + حاسوب) فقط.
-- الإصدارات السابقة: database/archive/schema_v1.sql .. schema_v5.sql
-- إصلاحات المراجعة [R-xx] من الإصدار 2 باقية. [V3-x] من الإصدار 3، و[V4] الجديد.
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
-- 2) المستخدمون: حسابات الدخول فقط [V4]
--    أعضاء الفريق الآخرون لا يحتاجون حساباً: يُكتبون بالاسم والرتبة في report_participants
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name             VARCHAR(150) NOT NULL,
  employee_no           VARCHAR(30)  NULL UNIQUE,             -- الرقم الوظيفي/العسكري
  military_rank         VARCHAR(50)  NULL,
  job_title             VARCHAR(100) NULL,
  org_unit_id           SMALLINT UNSIGNED NULL,               -- شعبته
  phone                 VARCHAR(20)  NULL,
  is_admin              TINYINT(1)   NOT NULL DEFAULT 0,      -- مدير النظام (القوائم، المستخدمين، إعادة الفتح)
  username              VARCHAR(50)  NOT NULL UNIQUE,
  password_hash         VARCHAR(255) NOT NULL,
  is_active             TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password  TINYINT(1)   NOT NULL DEFAULT 1,      -- [R-13]
  failed_logins         SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- [R-13]
  locked_until          DATETIME     NULL,
  password_changed_at   DATETIME     NULL,
  last_login_at         DATETIME     NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (org_unit_id) REFERENCES org_units(id)
) ENGINE=InnoDB;

-- [V5] صاحب الصلاحية على مرحلتين: مدير الشعبة يعتمد أولاً تقارير شعبته، ثم مدير الإدارة يعتمد نهائياً.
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

-- [V6] إعدادات النظام العامة (يغيّرها الأدمن، وكل تغيير يُسجَّل في audit_log)
CREATE TABLE settings (
  setting_key    VARCHAR(50) PRIMARY KEY,
  setting_value  VARCHAR(255) NOT NULL,
  updated_by     INT UNSIGNED NULL,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (updated_by) REFERENCES users(id),
  CONSTRAINT chk_set_freq CHECK (setting_key <> 'batch_frequency'
                                 OR setting_value IN ('weekly','monthly','manual')),
  CONSTRAINT chk_set_day  CHECK (setting_key <> 'batch_weekday'
                                 OR setting_value IN ('sun','mon','tue','wed','thu','fri','sat'))
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5ب) دفعات الشعبة إلى الإدارة [V6]
--    مدير الشعبة يعتمد التقارير فتتجمع (section_approved)، ثم تُرسل كلها في دفعة واحدة:
--    تلقائياً (scripts/send-batches.php من cron حسب إعداد batch_frequency الموحّد) أو يدوياً بزر "إرسال الآن".
-- ---------------------------------------------------------------------
CREATE TABLE report_batches (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  org_unit_id     SMALLINT UNSIGNED NOT NULL,                -- الشعبة المرسلة
  trigger_type    ENUM('weekly','monthly','manual') NOT NULL,
  period_from     DATE NULL,                                 -- للأسبوعي/الشهري
  period_to       DATE NULL,
  sent_by         INT UNSIGNED NULL,                         -- NULL = أرسلها النظام تلقائياً
  sent_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reports_count   SMALLINT UNSIGNED NOT NULL,
  note            VARCHAR(255) NULL,
  FOREIGN KEY (org_unit_id) REFERENCES org_units(id),
  FOREIGN KEY (sent_by)     REFERENCES users(id),
  KEY idx_unit (org_unit_id, sent_at),
  CONSTRAINT chk_batch_who    CHECK (trigger_type <> 'manual' OR sent_by IS NOT NULL),
  CONSTRAINT chk_batch_period CHECK ((period_from IS NULL) = (period_to IS NULL)
                                     AND (period_to IS NULL OR period_to >= period_from)),
  CONSTRAINT chk_batch_count  CHECK (reports_count > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6) التقرير (صيانة / حصر / محضر شخوص) [V3-5]
-- ---------------------------------------------------------------------
CREATE TABLE reports (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid                 CHAR(36) NOT NULL UNIQUE,             -- [R-17] يولّده النموذج: الضغط المزدوج لا يكرر التقرير
  report_type          ENUM('maintenance','inventory','site_visit') NOT NULL,
  report_year          SMALLINT UNSIGNED NULL,               -- [R-01] NULL للمسودة
  report_seq           INT UNSIGNED NULL,
  report_no            VARCHAR(20) AS (
                         CASE WHEN report_seq IS NULL THEN NULL
                              ELSE CONCAT(report_year, '-',
                                     LPAD(report_seq, GREATEST(4, CHAR_LENGTH(report_seq)), '0'))
                         END) STORED,
  created_by           INT UNSIGNED NOT NULL,                -- [V4] المرسل: التقرير مقيّد على حسابه بدل التوقيع
  org_unit_id          SMALLINT UNSIGNED NOT NULL,           -- [V5] الشعبة المسؤولة (شعبة لا إدارة): مديرها يعتمد أولاً، ثم مدير إدارتها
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
  content_hash         CHAR(64) NULL,                        -- [V3-6] بصمة المحتوى الحالي (تحسبها ContentHasher)
  submitted_hash       CHAR(64) NULL,                        -- [V4] البصمة التي أرسلها المرسل بحسابه (آخر إرسال)
  status               ENUM('draft','submitted','section_approved','forwarded','returned_to_section','returned','approved','cancelled') NOT NULL DEFAULT 'draft',
  version              INT UNSIGNED NOT NULL DEFAULT 1,      -- [R-05]
  first_submitted_at   DATETIME NULL,
  submitted_at         DATETIME NULL,
  section_approved_by  INT UNSIGNED NULL,                    -- [V5] اعتماد المرحلة الأولى (مدير الشعبة)
  section_approved_at  DATETIME NULL,
  batch_id             INT UNSIGNED NULL,                    -- [V6] آخر دفعة أُرسل فيها للإدارة
  reviewed_by          INT UNSIGNED NULL,                    -- آخر من اعتمد/أعاد/ألغى/أعاد الفتح
  reviewed_at          DATETIME NULL,
  review_note          TEXT NULL,
  deleted_at           DATETIME NULL,                        -- [R-09]
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  UNIQUE KEY uq_report_seq (report_year, report_seq),
  UNIQUE KEY uq_report_no (report_no),

  FOREIGN KEY (created_by)      REFERENCES users(id),
  FOREIGN KEY (reviewed_by)     REFERENCES users(id),
  FOREIGN KEY (section_approved_by) REFERENCES users(id),
  FOREIGN KEY (batch_id)        REFERENCES report_batches(id),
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
                                    AND content_hash IS NOT NULL AND submitted_hash IS NOT NULL)),
  CONSTRAINT chk_sent_intact CHECK (status NOT IN ('submitted','section_approved','forwarded','returned_to_section','approved')
                                    OR submitted_hash = content_hash), -- [V4] المحتوى ثابت ما دام عند المدراء
  CONSTRAINT chk_times       CHECK (finished_at IS NULL OR arrived_at IS NULL OR finished_at >= arrived_at),
  CONSTRAINT chk_stage1      CHECK ((status IN ('section_approved','forwarded','approved'))
                                    = (section_approved_by IS NOT NULL AND section_approved_at IS NOT NULL)), -- [V5] الإعادة تمسح المرحلة الأولى
  CONSTRAINT chk_two_people  CHECK (status <> 'approved' OR reviewed_by <> section_approved_by),             -- [V5] شخصان مختلفان
  CONSTRAINT chk_no_self_s1  CHECK (section_approved_by IS NULL OR section_approved_by <> created_by),
  CONSTRAINT chk_batch_set   CHECK (status NOT IN ('forwarded','approved') OR batch_id IS NOT NULL),       -- [V6]
  CONSTRAINT chk_reviewed    CHECK (status NOT IN ('section_approved','returned_to_section','approved','returned','cancelled')
                                    OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)), -- [R-05]
  CONSTRAINT chk_return_note CHECK (status NOT IN ('returned','returned_to_section','cancelled') OR review_note IS NOT NULL),
  CONSTRAINT chk_no_self     CHECK (reviewed_by IS NULL OR reviewed_by <> created_by),
  CONSTRAINT chk_submitted   CHECK (status = 'draft' OR submitted_at IS NOT NULL),
  CONSTRAINT chk_del_draft   CHECK (deleted_at IS NULL OR status = 'draft'),

  KEY idx_inbox       (org_unit_id, status, submitted_at),   -- وارد مدير الشعبة + ما ينتظر الإرسال
  KEY idx_batch       (batch_id, status),                    -- [V6] شاشة الدفعة عند مدير الإدارة
  KEY idx_creator     (created_by, status, created_at),
  KEY idx_dept_visit  (beneficiary_department_id, arrived_at),
  KEY idx_visit       (report_type, arrived_at),
  KEY idx_fault       (fault_type_id)
) ENGINE=InnoDB;

-- [V3-1][V4] فريق الزيارة (4-5 أفراد أحياناً): أسماء ورتب فقط، لا يلزم أن يكون لهم حساب.
-- المرسل (created_by) هو المسؤول عن صحة القائمة لأنها تدخل في بصمة التقرير.
CREATE TABLE report_participants (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id        INT UNSIGNED NOT NULL,
  line_no          SMALLINT UNSIGNED NOT NULL,
  full_name        VARCHAR(150) NOT NULL,
  staff_category   ENUM('military','technician','engineer','other') NOT NULL,
  military_rank    VARCHAR(50) NULL,
  UNIQUE KEY uq_line (report_id, line_no),
  FOREIGN KEY (report_id) REFERENCES reports(id),
  CONSTRAINT chk_part_name CHECK (CHAR_LENGTH(TRIM(full_name)) > 0),
  CONSTRAINT chk_part_rank CHECK (staff_category <> 'military' OR military_rank IS NOT NULL)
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

-- [R-11][V3-4] الصور والمرفقات. بصمتها sha256 تدخل في بصمة التقرير، فتبديل صورة يغيّر البصمة.
CREATE TABLE report_attachments (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id      INT UNSIGNED NOT NULL,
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

-- [V3-6][R-08] الاعتماد: سجل إضافة فقط. لقطة كاملة + بصمتها = النسخة الرسمية.
-- PDF يُولَّد عند الطلب من اللقطة (اختياري)، فلا يُخزَّن.
-- [V5] صفّان لكل اعتماد كامل: level = section ثم department. الاعتماد النهائي = آخر صف department عندما status = 'approved'.
CREATE TABLE report_approvals (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id       INT UNSIGNED NOT NULL,
  report_version  INT UNSIGNED NOT NULL,
  level           ENUM('section','department') NOT NULL,     -- [V5]
  approved_by     INT UNSIGNED NOT NULL,
  approved_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  content_hash    CHAR(64) NOT NULL,                         -- يساوي reports.content_hash لحظة الاعتماد
  snapshot        JSON NOT NULL,                             -- المحتوى + الفريق + البنود + البلاغات + بصمات الصور + المرسل
  snapshot_sha256 CHAR(64) NOT NULL,
  UNIQUE KEY uq_appr (report_id, report_version, level),
  FOREIGN KEY (report_id)   REFERENCES reports(id),
  FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- [R-10][V4] نسخة عند كل إرسال = "إقرار" المرسل بحسابه بهذا المحتوى بالذات
CREATE TABLE report_revisions (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id     INT UNSIGNED NOT NULL,
  revision_no   SMALLINT UNSIGNED NOT NULL,
  content_hash  CHAR(64) NOT NULL,
  snapshot      JSON NOT NULL,
  ip_address    VARCHAR(45) NULL,
  created_by    INT UNSIGNED NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rev (report_id, revision_no),
  FOREIGN KEY (report_id)  REFERENCES reports(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE report_status_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id    INT UNSIGNED NOT NULL,
  action       ENUM('submit','section_approve','forward','approve','return','return_to_section','cancel','reopen') NOT NULL,   -- [V3-6] reopen = إعادة فتح المعتمد
  from_status  ENUM('draft','submitted','section_approved','forwarded','returned_to_section','returned','approved','cancelled') NOT NULL,
  to_status    ENUM('draft','submitted','section_approved','forwarded','returned_to_section','returned','approved','cancelled') NOT NULL,
  user_id      INT UNSIGNED NULL,                            -- NULL فقط لإرسال الدفعة التلقائي
  content_hash CHAR(64) NOT NULL,                            -- [V4] بصمة المحتوى لحظة الإجراء
  batch_id     INT UNSIGNED NULL,                            -- [V6] للإجراءات forward/approve/return_to_section
  note         TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (user_id)   REFERENCES users(id),
  FOREIGN KEY (batch_id)  REFERENCES report_batches(id),
  KEY idx_report (report_id, created_at),
  CONSTRAINT chk_reopen_note CHECK (action NOT IN ('reopen','return','return_to_section','cancel') OR note IS NOT NULL),
  CONSTRAINT chk_log_user    CHECK (user_id IS NOT NULL OR action = 'forward')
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
--    القاعدة: أي تعديل على الفريق/البنود/البلاغات/المرفقات يجب أن يحدّث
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
  -- [V6] الانتقالات المسموحة فقط
  IF NEW.status <> OLD.status AND NOT (
       (OLD.status = 'draft'               AND NEW.status = 'submitted')
    OR (OLD.status = 'submitted'           AND NEW.status IN ('section_approved','returned','cancelled'))
    OR (OLD.status = 'section_approved'    AND NEW.status IN ('forwarded','returned','cancelled'))
    OR (OLD.status = 'forwarded'           AND NEW.status IN ('approved','returned_to_section','cancelled'))
    OR (OLD.status = 'returned_to_section' AND NEW.status IN ('section_approved','returned','cancelled'))
    OR (OLD.status = 'returned'            AND NEW.status = 'submitted')
    OR (OLD.status = 'approved'            AND NEW.status = 'returned')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Status transition not allowed';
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

-- [V4] سجل الإرسال والحالة هو الدليل على من أرسل ومن اعتمد: إضافة فقط
CREATE TRIGGER trg_revisions_no_update BEFORE UPDATE ON report_revisions
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Revisions are append-only';
END//

CREATE TRIGGER trg_status_log_no_update BEFORE UPDATE ON report_status_log
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Status log is append-only';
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

-- [V6] موعد الإرسال الموحّد (قيم مقترحة بانتظار التأكيد): أسبوعي، الخميس 14:00؛ الشهري آخر يوم في الشهر
INSERT INTO settings (setting_key, setting_value) VALUES
  ('batch_frequency', 'weekly'),
  ('batch_weekday',   'thu'),
  ('batch_time',      '14:00');

INSERT INTO schema_migrations (version) VALUES ('000_baseline_v6');

-- ---------------------------------------------------------------------
-- 10) مستخدم التطبيق بأقل صلاحيات [R-13]
-- ---------------------------------------------------------------------
-- CREATE USER 'reports_app'@'localhost' IDENTIFIED BY '...';
-- GRANT SELECT, INSERT, UPDATE ON reports_system.* TO 'reports_app'@'localhost';
-- GRANT DELETE ON reports_system.report_items        TO 'reports_app'@'localhost';   -- تعديل المسودة
-- GRANT DELETE ON reports_system.report_participants TO 'reports_app'@'localhost';
-- GRANT DELETE ON reports_system.report_tickets      TO 'reports_app'@'localhost';
-- REVOKE UPDATE ON report_status_log, report_revisions, report_approvals, audit_log (أو امنحها SELECT, INSERT فقط)
-- لا ALTER ولا DROP ولا TRIGGER للتطبيق؛ الترحيلات بمستخدم منفصل.
