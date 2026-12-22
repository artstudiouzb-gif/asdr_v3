<?php

declare(strict_types=1);

use App\Controllers\Admin\FormController;
use App\Core\Backup;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\RedirectException;
use App\Core\Session;
use App\Core\Xlsx;
use App\Models\ContentRevision;
use App\Models\FormDef;

/** Вход под новой учёткой с настоящей записью в реестре сессий. */
function sign_in_as(string $role): void
{
    $pdo = Database::pdo();
    $name = 'round2-' . $role . '-' . bin2hex(random_bytes(3));
    $pdo->prepare('INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)')->execute([$name, $name . '@example.uz', 'x', $role]);
    $id = (int) $pdo->lastInsertId();
    Session::start();
    $pdo->prepare('REPLACE INTO user_sessions (user_id, sid_hash) VALUES (?, ?)')->execute([$id, hash('sha256', Session::id())]);
    $_SESSION = [
        'user_id' => $id,
        'username' => $name,
        'role' => $role,
        'fingerprint' => (new ReflectionMethod(\App\Core\Auth::class, 'fingerprint'))->invoke(null),
    ];
}

test('Форма: почту для заявок меняет только тот, кому открыт журнал заявок', function (): void {
    ensure_test_db();
    $savedSession = $_SESSION ?? [];
    $savedPost = $_POST;
    $savedMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    try {
        $form = ['name' => 'Обращение', 'slug' => 'round-two-' . bin2hex(random_bytes(3)), 'success_message' => 'ok',
            'notify_email' => 'office@example.uz',
            'fields' => [['name' => 'phone', 'label' => 'Телефон', 'type' => 'text', 'required' => true]]];
        FormDef::create($form);
        $id = (int) Database::pdo()->query("SELECT id FROM forms WHERE slug = '" . $form['slug'] . "'")->fetchColumn();
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $save = static function (string $email) use ($form, $id): string {
            $_POST = ['csrf_token' => Csrf::token(), 'notify_email' => $email] + $form;
            try {
                (new FormController())->update(['id' => (string) $id]);
            } catch (RedirectException) {
                // так заканчивается успешное сохранение
            }

            return (string) (FormDef::findById($id)['notify_email'] ?? '');
        };

        // Письмо несёт заявку целиком: подставив свою почту, редактор читал бы
        // персональные данные, к журналу которых его не пускают.
        sign_in_as('editor');
        assert_same('office@example.uz', $save('editor@evil.example'));
        assert_contains('disabled', (string) strstr(render_view('app/Views/admin/forms/form.php', ['form' => FormDef::findById($id), 'error' => null, 'translations' => []]), 'id="notify_email"'));

        sign_in_as('admin');
        assert_same('new@example.uz', $save('new@example.uz'));
        assert_same('', $save(''), 'супер-администратор может и убрать адрес');
    } finally {
        $_SESSION = $savedSession;
        $_POST = $savedPost;
        if ($savedMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $savedMethod;
        }
    }
});

test('Восстановление: настройки сервера и исполняемые файлы из архива в загрузки не попадают', function (): void {
    ensure_test_db();
    $dir = sys_get_temp_dir() . '/round2_' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    try {
        $zip = new ZipArchive();
        $zip->open($dir . '/a.zip', ZipArchive::CREATE);
        $zip->addFromString('database.sql', 'SET NAMES utf8mb4;');
        foreach (['photo.jpg', 'doc/план.v2.pdf', '.htaccess', '.user.ini', 'x.php', 'doc/x.PHP.jpg', 'x.phtml'] as $name) {
            $zip->addFromString('uploads/public/' . $name, 'x');
        }
        $zip->close();

        $report = Backup::restore($dir . '/a.zip', [
            'host' => getenv('TEST_DB_HOST'), 'port' => getenv('TEST_DB_PORT') ?: '3306',
            'database' => getenv('TEST_DB_DATABASE'),
            'username' => getenv('TEST_DB_USERNAME'), 'password' => (string) getenv('TEST_DB_PASSWORD'),
        ], $dir . '/out');

        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/out', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $found[] = $file->getFilename();
        }
        sort($found);
        assert_same(['photo.jpg', 'план.v2.pdf'], $found);
        assert_same(2, $report['files']);
        assert_contains('.htaccess', implode(' ', $report['messages']), 'о пропуске сказано');
    } finally {
        exec('rm -rf ' . escapeshellarg($dir));
    }
});

test('XLSX: номер колонки из файла не раздувает ряд', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    try {
        $build = static function (string $ref) use ($path): void {
            file_put_contents($path, Xlsx::write([['а', 'б']]));
            $zip = new ZipArchive();
            $zip->open($path);
            $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('r="B1"', 'r="' . $ref . '"', $sheet));
            $zip->close();
        };
        $build('D1');
        assert_same([['а', '', '', 'б']], Xlsx::read($path), 'пропущенные ячейки добиваются как прежде');
        $build('ZZZZZZ1');
        try {
            Xlsx::read($path);
            throw new RuntimeException('таблица с невозможной колонкой принята');
        } catch (InvalidArgumentException $e) {
            assert_contains('велика', $e->getMessage());
        }
    } finally {
        @unlink($path);
    }
});

test('Версия новости помнит подписи и авторов фотографий', function (): void {
    ensure_test_db();
    $pdo = Database::pdo();
    $pdo->exec("INSERT INTO news (title, slug, content, status) VALUES ('Р2', 'round-two-news', 'т', 'draft')");
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO news_images (news_id, path, caption, credit) VALUES (?, '/a.jpg', 'Подпись', 'Пресс-служба')")->execute([$id]);
    ContentRevision::capture('news', $id, null);
    $revision = (int) $pdo->query("SELECT MAX(id) FROM content_revisions WHERE entity_type = 'news' AND entity_id = " . $id)->fetchColumn();

    ContentRevision::restore($revision, null);
    $row = $pdo->query('SELECT caption, credit FROM news_images WHERE news_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    assert_same(['caption' => 'Подпись', 'credit' => 'Пресс-служба'], $row);
});

test('Каталог: ссылка на файл — только адрес, а не исполняемый код', function (): void {
    // Адрес прежнего файла возвращается скрытым полем, то есть приходит из
    // формы: `javascript:` в нём стал бы ссылкой «Скачать» на сайте.
    $savedPost = $_POST;
    try {
        $field = ['name' => 'doc', 'label' => 'Файл', 'field_type' => 'file', 'required' => 0];
        $_POST = ['f_doc__keep' => 'javascript:alert(1)'];
        assert_same([], \App\Core\ContentFields::collect([$field])[0]);
        $_POST = ['f_doc__keep' => '/uploads/public/a.pdf'];
        assert_same(['doc' => '/uploads/public/a.pdf'], \App\Core\ContentFields::collect([$field])[0]);

        // Записи, сохранённые раньше, проверяет вывод.
        assert_same('', \App\Core\ContentFields::displayValue($field, 'javascript:alert(1)'));
        assert_contains('href="/uploads/public/a.pdf"', \App\Core\ContentFields::displayValue($field, '/uploads/public/a.pdf'));
    } finally {
        $_POST = $savedPost;
    }
});

test('Видео: номер ролика не делает адрес безопасным', function (): void {
    foreach (['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://youtu.be/dQw4w9WgXcQ', 'youtu.be/dQw4w9WgXcQ'] as $url) {
        assert_true(\App\Core\Video::isYoutube($url), $url);
    }
    assert_false(\App\Core\Video::isYoutube('javascript:alert(1)//youtube.com/watch?v=dQw4w9WgXcQ'));
});

test('Поиск панели: имена закрытых файлов видит только супер-администратор', function (): void {
    ensure_test_db();
    $savedSession = $_SESSION ?? [];
    try {
        $mark = 'vlozhenie' . bin2hex(random_bytes(4));
        $insert = Database::pdo()->prepare('INSERT INTO files (original_name, stored_name, mime_type, size, access_type) VALUES (?, ?, ?, 1, ?)');
        $insert->execute([$mark . '-open.pdf', $mark . '1.pdf', 'application/pdf', 'public']);
        $insert->execute([$mark . '-secret.pdf', $mark . '2.pdf', 'application/pdf', 'protected']);
        $titles = static function () use ($mark): array {
            $found = array_column(\App\Core\Search::query($mark), 'title');
            sort($found);

            return $found;
        };

        sign_in_as('editor');
        assert_same([$mark . '-open.pdf'], $titles());
        sign_in_as('admin');
        assert_same([$mark . '-open.pdf', $mark . '-secret.pdf'], $titles());
    } finally {
        $_SESSION = $savedSession;
    }
});
