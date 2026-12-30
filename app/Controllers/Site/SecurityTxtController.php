<?php

declare(strict_types=1);

namespace App\Controllers\Site;

use App\Core\AppUrl;
use App\Core\View;
use App\Models\Language;
use App\Models\Setting;

/**
 * /.well-known/security.txt (RFC 9116): куда сообщить об уязвимости. Адрес —
 * «Email для обращений» из настроек; без него файла нет, потому что поле
 * Contact обязательно.
 */
final class SecurityTxtController
{
    private const VALID_DAYS = 180;

    public function show(): void
    {
        $txt = self::text(
            (string) Setting::get('contact_email', ''),
            AppUrl::base(),
            Language::publicCodes(),
            time()
        );
        if ($txt === '') {
            http_response_code(404);
            View::render('errors/404');
            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=86400');
        echo $txt;
    }

    /** @param list<string> $langs */
    public static function text(string $email, string $baseUrl, array $langs, int $now): string
    {
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        // Срок обязателен и не должен истечь сам: считается от дня запроса.
        return 'Contact: mailto:' . $email . "\n"
            . 'Expires: ' . gmdate('Y-m-d\T00:00:00\Z', $now + self::VALID_DAYS * 86400) . "\n"
            . ($langs !== [] ? 'Preferred-Languages: ' . implode(', ', $langs) . "\n" : '')
            . 'Canonical: ' . rtrim($baseUrl, '/') . "/.well-known/security.txt\n";
    }
}
