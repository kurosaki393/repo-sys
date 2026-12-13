<?php
declare(strict_types=1);

namespace App;

/** خطأ يُعرض للمستخدم كما هو (رسالة عربية)، لا خطأ برمجي */
final class UserError extends \RuntimeException
{
}
