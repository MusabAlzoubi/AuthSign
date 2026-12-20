<?php

declare(strict_types=1);

namespace backend\components;

/**
 * Arabic versions of the AdminService (core) error messages. The core stays
 * English and framework-free; the dashboard translates its known messages by
 * pattern and shows anything unknown as is.
 */
final class CoreMessages
{
    /** @var array<string,string> regex => Arabic template ($1, $2 … are captured values) */
    private const AR = [
        "/^A client with id '(.+)' already exists\\.$/u" => 'يوجد تطبيق بالمعرّف «$1» مسبقاً.',
        '/^Disable the client first \\(this revokes its tokens\\), then delete it once they have expired\\.$/u' => 'عطّل التطبيق أولاً (يُلغي ذلك رموزه)، ثم احذفه بعد انتهاء صلاحيتها.',
        '/^Tokens of this client may still be valid; it can be deleted after (.+) UTC \\(keep it disabled until then\\)\\.$/u' => 'قد تكون رموز هذا التطبيق ما زالت صالحة؛ يمكن حذفه بعد $1 بالتوقيت العالمي (أبقه معطّلاً حتى ذلك الحين).',
        "/^Key '(.+)' is not the issuer's signing key \\(AUTH_SIGNING_KID=(.+)\\)\\. Deploy it to the issuer first, then activate it\\.$/u" => 'المفتاح «$1» ليس مفتاح التوقيع لدى المُصدِر (AUTH_SIGNING_KID=$2). انشره على المُصدِر أولاً ثم فعّله.',
        "/^Key '(.+)' is active\\. Activate its replacement instead; that retires this one\\.$/u" => 'المفتاح «$1» نشط. فعّل المفتاح البديل بدلاً من ذلك؛ وسيُتقاعد هذا تلقائياً.',
        "/^Key '(.+)' is active\\. Activate its replacement first\\.$/u" => 'المفتاح «$1» نشط. فعّل المفتاح البديل أولاً.',
        "/^Tokens signed by '(.+)' may still be valid; it can be deleted after (.+) UTC \\(or delete it as compromised\\)\\.$/u" => 'قد تكون الرموز الموقّعة بالمفتاح «$1» ما زالت صالحة؛ يمكن حذفه بعد $2 بالتوقيت العالمي (أو احذفه كمفتاح مُخترَق).',
        "/^Unknown key '(.+)'\\.$/u" => 'مفتاح غير معروف «$1».',
        "/^Key '(.+)' is the issuer's current signing key \\(AUTH_SIGNING_KID\\); cannot retire it\\. Deploy and activate a new key first\\.$/u" => 'المفتاح «$1» هو مفتاح التوقيع الحالي للمُصدِر (AUTH_SIGNING_KID)؛ لا يمكن إحالته للتقاعد. انشر مفتاحاً جديداً وفعّله أولاً.',
        "/^Key '(.+)' is the issuer's current signing key \\(AUTH_SIGNING_KID\\); cannot delete it\\. Deploy and activate a new key first\\.$/u" => 'المفتاح «$1» هو مفتاح التوقيع الحالي للمُصدِر (AUTH_SIGNING_KID)؛ لا يمكن حذفه. انشر مفتاحاً جديداً وفعّله أولاً.',
        "/^Unknown client '(.+)'\\.$/u" => 'تطبيق غير معروف «$1».',
        '/^Client id must be 2–100 chars: a letter then letters, digits, dot, dash or underscore\\.$/u' => 'معرّف التطبيق من 2 إلى 100 حرف: يبدأ بحرف لاتيني ثم حروف أو أرقام أو نقطة أو شرطة أو شرطة سفلية.',
        '/^A client name \\(1–190 chars\\) is required\\.$/u' => 'اسم التطبيق مطلوب (من 1 إلى 190 حرفاً).',
        "/^Invalid scope '(.+)'\\. Use module:read, module:write or an endpoint route module\\/controller\\/action\\.$/u" => 'صلاحية غير صالحة «$1». استخدم module:read أو module:write أو مسار نقطة وصول module/controller/action.',
        "/^Invalid scope '(.+)'\\. Use module:read or module:write\\.$/u" => 'صلاحية غير صالحة «$1». استخدم module:read أو module:write.',
        '/^At least one scope \\(module:read, module:write or an endpoint route\\) is required\\.$/u' => 'صلاحية واحدة على الأقل مطلوبة (module:read أو module:write أو مسار نقطة وصول).',
        '/^The scopes are too long together \\((\\d+) characters\\); the limit is (\\d+)\\.$/u' => 'الصلاحيات معاً أطول من اللازم ($1 حرفاً)؛ الحد الأقصى $2.',
        '/^Too many scopes \\((\\d+)\\); the limit is (\\d+)\\.$/u' => 'عدد الصلاحيات كبير جداً ($1)؛ الحد الأقصى $2.',
        "/^Token TTL must be between 60 and (\\d+) seconds \\(the issuer's AUTH_MAX_TTL\\)\\.$/u" => 'مدة صلاحية الرمز يجب أن تكون بين 60 و$1 ثانية (AUTH_MAX_TTL لدى المُصدِر).',
        // Route overrides (AuthSign\Scope\ScopeOverrides, ScopeCatalogService).
        '/^A route is "module\\/controller\\/action" \\(Yii ids: lowercase letters, digits, dot, dash, underscore\\)\\.$/u' => 'المسار بصيغة "module/controller/action" (معرّفات Yii: حروف لاتينية صغيرة أو أرقام أو نقطة أو شرطة أو شرطة سفلية).',
        '/^No override for this route\\.$/u' => 'لا يوجد تجاوز لهذا المسار.',
        // Scope catalog import (AuthSign\Scope\Catalog\OpenApiCatalogParser).
        '/^The file is too large \\(limit (\\d+) KB\\)\\.$/u' => 'الملف كبير جداً (الحد $1 كيلوبايت).',
        '/^The file is empty\\.$/u' => 'الملف فارغ.',
        '/^The JSON is nested too deeply \\(limit (\\d+) levels\\)\\.$/u' => 'تداخل JSON عميق جداً (الحد $1 مستوى).',
        '/^The file is not valid JSON\\.$/u' => 'الملف ليس JSON صالحاً.',
        '/^The file is not an OpenAPI document \\(expected a JSON object\\)\\.$/u' => 'الملف ليس مستند OpenAPI (المتوقع كائن JSON).',
        '/^The file is not an OpenAPI 3\\.x or Swagger 2\\.0 document \\(no "openapi"\\/"swagger" version\\)\\.$/u' => 'الملف ليس مستند OpenAPI 3.x أو Swagger 2.0 (لا يوجد إصدار "openapi"/"swagger").',
        '/^The document has no "paths" object\\.$/u' => 'المستند لا يحتوي على كائن "paths".',
        '/^Too many operations \\(limit (\\d+)\\)\\.$/u' => 'عدد العمليات كبير جداً (الحد $1).',
        '/^The JSON has too many objects or arrays \\(limit (\\d+)\\)\\.$/u' => 'يحتوي JSON على عدد كبير جداً من الكائنات أو المصفوفات (الحد $1).',
        '/^The JSON has too many values \\(limit (\\d+)\\)\\.$/u' => 'يحتوي JSON على عدد كبير جداً من القيم (الحد $1).',
        '/^Too many paths \\(limit (\\d+)\\)\\.$/u' => 'عدد المسارات كبير جداً (الحد $1).',
        '/^Too many modules \\(limit (\\d+)\\)\\.$/u' => 'عدد الوحدات كبير جداً (الحد $1).',
        '/^No usable operations were found in the document\\.$/u' => 'لم يُعثر على أي عملية صالحة في المستند.',
        // Per-token revocation (AuthSign\Admin\TokenAdmin).
        '/^A reason \\(1–190 characters\\) is required to revoke a token\\.$/u' => 'السبب مطلوب لإلغاء الرمز (من 1 إلى 190 حرفاً).',
        '/^Unknown token\\.$/u' => 'رمز غير معروف.',
        '/^This token is already revoked\\.$/u' => 'هذا الرمز مُلغى مسبقاً.',
        '/^This token has already expired; there is nothing to revoke\\.$/u' => 'انتهت صلاحية هذا الرمز مسبقاً؛ لا يوجد ما يُلغى.',
        '/^Too many individually revoked tokens are still valid \\(limit (\\d+)\\)\\. Revoke all tokens of the client instead\\.$/u' => 'عدد الرموز المُلغاة فردياً والتي ما زالت صالحة كبير جداً (الحد $1). ألغِ جميع رموز التطبيق بدلاً من ذلك.',
        // Dashboard accounts (AuthSign\Admin\AdminUsers).
        '/^Username: 1–190 printable characters, no spaces\\.$/u' => 'اسم المستخدم: من 1 إلى 190 حرفاً قابلاً للطباعة، بلا مسافات.',
        "/^An account named '(.+)' already exists\\.$/u" => 'يوجد حساب باسم «$1» مسبقاً.',
        '/^Role must be admin or viewer\\.$/u' => 'الدور يجب أن يكون admin أو viewer.',
        '/^Password must be at least (\\d+) characters\\.$/u' => 'كلمة المرور يجب ألا تقل عن $1 حرفاً.',
        "/^Unknown account '(.+)'\\.$/u" => 'حساب غير معروف «$1».',
        '/^This is the last enabled admin; it cannot be demoted\\.$/u' => 'هذا آخر مسؤول مفعّل؛ لا يمكن خفض دوره.',
        '/^This is the last enabled admin; it cannot be disabled\\.$/u' => 'هذا آخر مسؤول مفعّل؛ لا يمكن تعطيله.',
        '/^You cannot change your own account here\\. Ask another admin, or use the console \\(\\.\\/yii admin\\/…\\)\\.$/u' => 'لا يمكنك تغيير حسابك من هنا. اطلب ذلك من مسؤول آخر، أو استخدم سطر الأوامر (‎./yii admin/…‎).',
    ];

    public static function translate(string $message): string
    {
        if (!LanguageSelector::isArabic()) {
            return $message;
        }
        foreach (self::AR as $pattern => $template) {
            if (preg_match($pattern, $message, $m) === 1) {
                return (string) preg_replace_callback('/\$(\d)/', static function (array $x) use ($m): string {
                    return $m[(int) $x[1]] ?? '';
                }, $template);
            }
        }

        return $message;
    }

    /** @return string[] the patterns (for the test that keeps them in sync with the core) */
    public static function patterns(): array
    {
        return array_keys(self::AR);
    }
}
