<?php
declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\UserError;
use Psr\Http\Message\UploadedFileInterface;

/**
 * صور التقرير: فحص النوع الحقيقي، تصغير وحذف بيانات الموقع (EXIF) بإعادة الحفظ،
 * اسم عشوائي، بصمة sha256 تدخل في بصمة التقرير [R-11]
 */
final class AttachmentService
{
    private array $cfg;

    public function __construct(private Db $db, private ReportService $reports, private AccessPolicy $access, \Psr\Container\ContainerInterface $c)
    {
        $this->cfg = $c->get('settings')['uploads'];
    }

    public function upload(array $user, int $reportId, UploadedFileInterface $file, ?string $caption): void
    {
        $r = $this->reports->findOrFail($reportId);
        if (!$this->access->canEdit($user, $r)) {
            throw new UserError('لا يمكن إضافة صور لهذا التقرير الآن.');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new UserError($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE
                ? 'حجم الصورة أكبر من المسموح.' : 'لم يكتمل رفع الصورة.');
        }
        if ($file->getSize() > $this->cfg['max_bytes']) {
            throw new UserError('حجم الصورة أكبر من ' . intdiv($this->cfg['max_bytes'], 1048576) . ' ميجابايت.');
        }
        $count = (int)$this->db->value('SELECT COUNT(*) FROM report_attachments WHERE report_id = ? AND deleted_at IS NULL', [$reportId]);
        if ($count >= 20) {
            throw new UserError('الحد الأقصى 20 صورة للتقرير.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'rs');
        $file->moveTo($tmp);
        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
            if (!in_array($mime, $this->cfg['types'], true)) {
                throw new UserError('الملف ليس صورة (JPG أو PNG أو WEBP).');
            }

            $relDir = date('Y') . '/' . $reportId;
            $dir = $this->cfg['dir'] . '/' . $relDir;
            if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create upload dir');
            }
            $name = bin2hex(random_bytes(16));
            [$ext, $finalMime] = $this->reencode($tmp, $mime, "{$dir}/{$name}");
            $path = "{$dir}/{$name}.{$ext}";

            $this->db->transaction(function () use ($reportId, $file, $caption, $relDir, $name, $ext, $finalMime, $path, $user) {
                $this->db->run(
                    'INSERT INTO report_attachments (report_id, kind, caption, original_name, stored_path, mime_type, size_bytes, sha256, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$reportId, 'photo', $caption ? mb_substr(trim($caption), 0, 255) : null,
                     mb_substr((string)$file->getClientFilename(), 0, 255), "{$relDir}/{$name}.{$ext}",
                     $finalMime, filesize($path), hash_file('sha256', $path), $user['id']]
                );
                $this->reports->refreshHash($reportId);
            });
        } finally {
            @unlink($tmp);
        }
    }

    public function delete(array $user, int $attachmentId): int
    {
        $a = $this->db->one('SELECT * FROM report_attachments WHERE id = ? AND deleted_at IS NULL', [$attachmentId])
            ?? throw new UserError('الصورة غير موجودة.');
        $r = $this->reports->findOrFail((int)$a['report_id']);
        if (!$this->access->canEdit($user, $r)) {
            throw new UserError('لا يمكن حذف صور هذا التقرير الآن.');
        }
        $this->db->transaction(function () use ($a, $user) {
            $this->db->run('UPDATE report_attachments SET deleted_at = NOW(), deleted_by = ? WHERE id = ?', [$user['id'], $a['id']]);
            $this->reports->refreshHash((int)$a['report_id']);
        });
        return (int)$a['report_id'];
    }

    /** يعيد [المسار الكامل, نوع الملف] بعد التحقق من الصلاحية */
    public function fileFor(array $user, int $attachmentId): array
    {
        $a = $this->db->one('SELECT * FROM report_attachments WHERE id = ?', [$attachmentId])
            ?? throw new UserError('الصورة غير موجودة.');
        $r = $this->reports->findOrFail((int)$a['report_id']);
        if (!$this->access->canView($user, $r)) {
            throw new UserError('ليست لديك صلاحية.');
        }
        return [$this->cfg['dir'] . '/' . $a['stored_path'], $a['mime_type']];
    }

    /** يعيد حفظ الصورة (يحذف EXIF ويصغّرها). بدون GD تُحفظ كما هي */
    private function reencode(string $src, string $mime, string $destNoExt): array
    {
        if (!function_exists('imagecreatefromstring')) {
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
            copy($src, "{$destNoExt}.{$ext}");
            return [$ext, $mime];
        }
        $img = @imagecreatefromstring((string)file_get_contents($src));
        if (!$img) {
            throw new UserError('تعذّر قراءة الصورة.');
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int)(@exif_read_data($src)['Orientation'] ?? 1);
            $img = match ($o) { 3 => imagerotate($img, 180, 0), 6 => imagerotate($img, -90, 0), 8 => imagerotate($img, 90, 0), default => $img };
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $max = $this->cfg['max_side'];
        if (max($w, $h) > $max) {
            $ratio = $max / max($w, $h);
            $img = imagescale($img, (int)round($w * $ratio), (int)round($h * $ratio));
        }
        imagejpeg($img, "{$destNoExt}.jpg", 82);
        imagedestroy($img);
        return ['jpg', 'image/jpeg'];
    }
}
