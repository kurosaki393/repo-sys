-- =====================================================================
-- نظام التقارير الفنية - قاعدة بيانات مبدئية
-- MySQL 8 / MariaDB 10.6+  ·  utf8mb4 (العربية كاملة)
-- =====================================================================
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS reports_system
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE reports_system;

-- ---------------------------------------------------------------------
-- 1) المستخدمون: مهندس / مشرف / مدير نظام
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(150) NOT NULL,
  username       VARCHAR(50)  NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,              -- password_hash() في PHP
  role           ENUM('engineer','supervisor','admin') NOT NULL DEFAULT 'engineer',
  job_title      VARCHAR(100) NULL,                  -- مثل: مهندس
  phone          VARCHAR(20)  NULL,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  last_login_at  DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2) القوائم التي تُدار من لوحة التحكم
-- ---------------------------------------------------------------------
CREATE TABLE regions (                -- المنطقة
  id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL UNIQUE,
  is_active  TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE cities (                 -- المدينة
  id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  region_id  SMALLINT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_city (region_id, name),
  FOREIGN KEY (region_id) REFERENCES regions(id)
) ENGINE=InnoDB;

CREATE TABLE departments (            -- الإدارة
  id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(150) NOT NULL UNIQUE,
  is_active  TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE sections (               -- القسم (يتبع إدارة)
  id             SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  department_id  SMALLINT UNSIGNED NOT NULL,
  name           VARCHAR(150) NOT NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_section (department_id, name),
  FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB;

CREATE TABLE fault_types (            -- أنواع الأعطال الأساسية
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL UNIQUE,
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE visit_results (          -- نتيجة الزيارة
  id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL UNIQUE,
  is_no_fault TINYINT(1) NOT NULL DEFAULT 0,   -- لحساب نسبة "لا يوجد عطل"
  sort_order  SMALLINT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3) ترقيم البلاغات: سنة-تسلسل (2026-0001) بلا تكرار
-- ---------------------------------------------------------------------
CREATE TABLE report_sequences (
  year     SMALLINT UNSIGNED PRIMARY KEY,
  last_no  INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
-- الاستخدام داخل transaction:
--   INSERT INTO report_sequences (year,last_no) VALUES (2026, LAST_INSERT_ID(1))
--     ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1);
--   SELECT LAST_INSERT_ID();   -- = الرقم التالي، ثم report_no = CONCAT(year,'-',LPAD(n,4,'0'))

-- ---------------------------------------------------------------------
-- 4) البلاغ / التقرير الفني (سجل واحد لكل زيارة)
-- ---------------------------------------------------------------------
CREATE TABLE reports (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_no            VARCHAR(20) NOT NULL UNIQUE,          -- 2026-0001
  engineer_id          INT UNSIGNED NOT NULL,                -- كاتب التقرير
  -- الجهة المستفيدة
  department_id        SMALLINT UNSIGNED NOT NULL,
  section_id           SMALLINT UNSIGNED NULL,
  city_id              SMALLINT UNSIGNED NOT NULL,           -- المنطقة تُعرف من المدينة
  location_details     VARCHAR(255) NULL,                    -- مبنى / مكتب
  -- المشكلة والنتيجة
  problem_description  TEXT NOT NULL,
  fault_type_id        SMALLINT UNSIGNED NULL,               -- NULL عند اختيار "أخرى"
  fault_type_other     VARCHAR(150) NULL,                    -- نص "أخرى"
  visit_result_id      SMALLINT UNSIGNED NULL,
  action_taken         TEXT NULL,                            -- الإجراء المتخذ والملاحظات
  arrived_at           DATETIME NULL,
  finished_at          DATETIME NULL,
  -- مندوب الجهة المستفيدة
  beneficiary_rep_name VARCHAR(150) NULL,
  beneficiary_rep_rank VARCHAR(50)  NULL,
  -- الحالة والاعتماد
  status               ENUM('draft','submitted','returned','approved') NOT NULL DEFAULT 'draft',
  submitted_at         DATETIME NULL,
  reviewed_by          INT UNSIGNED NULL,                    -- المشرف
  reviewed_at          DATETIME NULL,
  supervisor_note      TEXT NULL,                            -- سبب الإعادة
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  FOREIGN KEY (engineer_id)     REFERENCES users(id),
  FOREIGN KEY (reviewed_by)     REFERENCES users(id),
  FOREIGN KEY (department_id)   REFERENCES departments(id),
  FOREIGN KEY (section_id)      REFERENCES sections(id),
  FOREIGN KEY (city_id)         REFERENCES cities(id),
  FOREIGN KEY (fault_type_id)   REFERENCES fault_types(id),
  FOREIGN KEY (visit_result_id) REFERENCES visit_results(id),

  -- نوع عطل أساسي أو نص "أخرى"، لا الاثنان معاً
  CONSTRAINT chk_fault CHECK (fault_type_id IS NULL OR fault_type_other IS NULL),
  CONSTRAINT chk_times CHECK (finished_at IS NULL OR arrived_at IS NULL OR finished_at >= arrived_at),

  KEY idx_status        (status, submitted_at),
  KEY idx_engineer      (engineer_id, created_at),
  KEY idx_department    (department_id, created_at),
  KEY idx_fault         (fault_type_id),
  KEY idx_fault_other   (fault_type_other),
  KEY idx_created       (created_at)
) ENGINE=InnoDB;

-- مرفقات (صور الجهاز، إلخ) – الملف على القرص والمسار هنا
CREATE TABLE report_attachments (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id      INT UNSIGNED NOT NULL,
  original_name  VARCHAR(255) NOT NULL,
  stored_path    VARCHAR(255) NOT NULL,
  mime_type      VARCHAR(100) NOT NULL,
  size_bytes     INT UNSIGNED NOT NULL,
  uploaded_by    INT UNSIGNED NOT NULL,
  uploaded_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id)   REFERENCES reports(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- سجل انتقالات الحالة: من فعل ماذا ومتى (لا يُعدَّل ولا يُحذف)
CREATE TABLE report_status_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id    INT UNSIGNED NOT NULL,
  from_status  ENUM('draft','submitted','returned','approved') NULL,
  to_status    ENUM('draft','submitted','returned','approved') NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  note         TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES reports(id),
  FOREIGN KEY (user_id)   REFERENCES users(id),
  KEY idx_report (report_id, created_at)
) ENGINE=InnoDB;

-- سجل تدقيق عام لتعديلات لوحة التحكم والدخول
CREATE TABLE audit_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NULL,
  action      VARCHAR(50)  NOT NULL,      -- login, create, update, disable...
  entity      VARCHAR(50)  NULL,          -- users, departments, fault_types...
  entity_id   INT UNSIGNED NULL,
  details     TEXT NULL,                  -- JSON بالقيم قبل/بعد
  ip_address  VARCHAR(45)  NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  KEY idx_entity (entity, entity_id),
  KEY idx_created (created_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5) واجهات جاهزة للإحصاءات
-- ---------------------------------------------------------------------
-- الأعطال المكتوبة تحت "أخرى" وتكرارها (لتحويل المتكرر لنوع أساسي)
CREATE VIEW v_other_faults AS
SELECT TRIM(fault_type_other) AS fault_text, COUNT(*) AS times, MAX(created_at) AS last_seen
FROM reports
WHERE fault_type_other IS NOT NULL AND fault_type_other <> ''
GROUP BY TRIM(fault_type_other);

-- ملخص شهري لكل إدارة: العدد، نسبة لا يوجد عطل، متوسط مدة العمل بالدقائق
CREATE VIEW v_monthly_by_department AS
SELECT DATE_FORMAT(r.created_at, '%Y-%m') AS month,
       d.name                              AS department,
       COUNT(*)                            AS reports,
       SUM(vr.is_no_fault = 1)             AS no_fault,
       ROUND(AVG(TIMESTAMPDIFF(MINUTE, r.arrived_at, r.finished_at))) AS avg_minutes
FROM reports r
JOIN departments d        ON d.id = r.department_id
LEFT JOIN visit_results vr ON vr.id = r.visit_result_id
GROUP BY month, d.name;

-- ---------------------------------------------------------------------
-- 6) بيانات أولية (أمثلة – تُعدّل من لوحة التحكم)
-- ---------------------------------------------------------------------
INSERT INTO regions (name) VALUES ('عسير');
INSERT INTO cities (region_id, name) VALUES (1, 'أبها');

INSERT INTO fault_types (name, sort_order) VALUES
  ('شبكة واتصال', 1), ('جهاز حاسب', 2), ('طابعة', 3),
  ('برنامج أو نظام', 4), ('كاميرات مراقبة', 5);

INSERT INTO visit_results (name, is_no_fault, sort_order) VALUES
  ('تم الإصلاح', 0, 1),
  ('لا يوجد عطل', 1, 2),
  ('يحتاج قطعة غيار', 0, 3),
  ('تحويل لجهة أخرى', 0, 4);

-- حساب مدير النظام الأول: غيّر كلمة المرور فور الدخول
-- (القيمة أدناه placeholder؛ يُولَّد الهاش الحقيقي من PHP عند التثبيت)
INSERT INTO users (full_name, username, password_hash, role)
VALUES ('مدير النظام', 'admin', 'CHANGE_ME_ON_INSTALL', 'admin');
