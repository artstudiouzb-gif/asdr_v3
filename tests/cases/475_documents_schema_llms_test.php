<?php

declare(strict_types=1);

use App\Controllers\Site\SitemapController;
use App\Core\BlockRenderer;
use App\Core\Database;
use App\Core\SchemaOrg;
use App\Core\Seo\LlmsTxt;
use App\Core\SeoHelper;
use App\Models\Setting;

test('Разметка документов: издание подписано ведомством, акт с номером — нет (БД)', function () {
    ensure_test_db();
    $schema = SchemaOrg::documents([
        ['title' => 'Доклад', 'url' => '/uploads/public/report.pdf', 'cover' => '/uploads/public/c.jpg',
            'description' => '<p>Итоги<br>года</p>', 'added' => '2026-12-04'],
        ['title' => 'Постановление', 'url' => '/uploads/public/act.pdf', 'cover' => '/uploads/public/c.jpg',
            'number' => 'ПП-1', 'date' => '01.02.2026'],
        ['title' => 'Без файла'],
        ['title' => 'Чужой указ', 'url' => 'https://lex.uz/docs/1'],
        ['title' => 'Чужой файл', 'url' => 'https://lex.uz/1.pdf'],
        ['title' => 'Раздел', 'url' => '/catalog/documenty'],
        ['title' => 'Дата словами', 'url' => '/uploads/public/x.docx', 'date' => 'вчера', 'added' => '2026-02-31'],
    ], 'https://x.uz/');
    assert_same(3, count($schema['@graph']), 'размечаются только свои файлы');
    [$report, $act, $plain] = $schema['@graph'];
    $org = ['@id' => SeoHelper::organizationId('https://x.uz')];

    assert_same('Report', $report['@type']);
    assert_same($org, $report['author']);
    assert_same('Итоги года', $report['description']);
    assert_same('2026-12-04', $report['datePublished']);
    assert_same('https://x.uz/uploads/public/c.jpg', $report['image']);
    assert_same('https://x.uz/uploads/public/report.pdf', $report['encoding'][0]['contentUrl']);
    assert_same('application/pdf', $report['encoding'][0]['encodingFormat']);

    assert_same('DigitalDocument', $act['@type']);
    assert_false(isset($act['author']), 'закон написало не ведомство сайта');
    assert_same($org, $act['publisher']);
    assert_same('ПП-1', $act['identifier']);
    assert_same('2026-02-01', $act['dateCreated']);

    assert_false(isset($plain['dateCreated']) || isset($plain['datePublished']), 'несуществующая дата в разметку не идёт');
    assert_same([], SchemaOrg::documents([['title' => 'Д', 'url' => '/a.pdf']], ''), 'без домена адреса были бы относительными');
});

test('Блок «Документы» печатает разметку, пустой — нет (БД)', function () {
    ensure_test_db();
    $render = static fn (array $items): string => (string) BlockRenderer::render([
        'id' => 4751, 'type' => 'docs_list',
        'data' => json_encode(['variant' => 'acts', 'items' => $items], JSON_UNESCAPED_UNICODE),
    ])['html'];
    $html = $render([['title' => 'A</script>', 'url' => '/uploads/public/a.pdf']]);
    assert_same(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m));
    $data = json_decode($m[1], true);
    assert_same('A</script>', $data['@graph'][0]['name'], 'название не закрывает тег разметки');
    assert_not_contains('ld+json', $render([]));
});

test('llms.txt собран из меню и опубликованных материалов (БД)', function () {
    ensure_test_db();
    $pdo = Database::pdo();
    $pdo->exec('DELETE FROM search_index');
    $pdo->exec('DELETE FROM menu_items');
    $lang = App\Models\Language::defaultCode();
    Setting::set('site_name', 'Агентство');
    Setting::set('default_meta_description', "Первая строка\nвторая");

    $menu = $pdo->prepare("INSERT INTO menu_items (lang, title, url_type, url_value, is_active, sort_order) VALUES (?, ?, 'custom', ?, 1, ?)");
    $menu->execute([$lang, 'Раздел', '/about', 1]);
    $menu->execute([$lang, 'Чужой', 'https://other.example/', 2]);
    $menu->execute([$lang, 'Группа', '#', 3]);
    (new ReflectionProperty(App\Models\MenuItem::class, 'activeRequestCache'))->setValue(null, []);

    $row = $pdo->prepare("INSERT INTO search_index (entity, entity_id, lang, type_label, title, url, excerpt, body, sort_date, visible_from)
                          VALUES (?, 1, ?, '', ?, ?, ?, '', NOW(), ?)");
    $row->execute(['page', $lang, 'Раздел', '/about', 'О нас', null]);
    $row->execute(['document', $lang, 'Доклад [2026]', '/uploads/public/r (1).pdf', '', null]);
    $row->execute(['news', $lang, 'Новость', '/news/a', 'Анонс', '2020-01-01 00:00:00']);
    $row->execute(['news', $lang, 'Завтрашняя', '/news/b', '', '2099-01-01 00:00:00']);

    // Запись каталога — документ, только когда файл у неё действительно есть.
    $pdo->exec("INSERT INTO content_types (slug, name) VALUES ('llms-docs', 'Документы')");
    $type = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO content_type_fields (type_id, name, label, field_type) VALUES ($type, 'doc_file', 'Файл', 'file')");
    foreach (['С файлом' => '{"doc_file":"/uploads/public/e.pdf"}', 'Пустая' => '{"doc_file":""}'] as $title => $json) {
        $pdo->prepare("INSERT INTO content_entries (type_id, title, slug, status, data) VALUES (?, ?, ?, 'published', ?)")
            ->execute([$type, $title, md5($title), $json]);
        $pdo->prepare("INSERT INTO search_index (entity, entity_id, lang, type_label, title, url, body) VALUES ('entry', ?, ?, '', ?, ?, '')")
            ->execute([(int) $pdo->lastInsertId(), $lang, $title, '/catalog/llms-docs/' . md5($title)]);
    }

    $txt = LlmsTxt::build('https://x.uz/');
    assert_contains('- [С файлом](https://x.uz/catalog/llms-docs/', $txt);
    assert_not_contains('Пустая', $txt);
    assert_true(str_starts_with($txt, "# Агентство\n\n> Первая строка вторая\n"), $txt);
    assert_contains('- [Раздел](https://x.uz/about): О нас', $txt);
    assert_not_contains('other.example', $txt);
    assert_not_contains('Группа', $txt);
    assert_contains('- [Доклад (2026)](https://x.uz/uploads/public/r%20%281%29.pdf)', $txt, 'скобки не рвут ссылку');
    assert_contains('- [Новость](https://x.uz/news/a): Анонс', $txt);
    assert_not_contains('Завтрашняя', $txt, 'отложенная новость ещё не вышла');
    assert_contains('(https://x.uz/sitemap.xml)', $txt);

    // Индекс производный: без него файл короче, но остаётся файлом.
    $pdo->exec('DELETE FROM search_index');
    assert_contains('- [Раздел](https://x.uz/about)', LlmsTxt::build('https://x.uz'));
    assert_true(method_exists(SitemapController::class, 'llms'));
});
