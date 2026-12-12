<?php

declare(strict_types=1);

use App\Core\TranslationGroupHelper;

/*
 * Язык новой записи выбирает редактор. Карточка «Язык и переводы» у новой
 * новости (страницы, проекта) несла только скрытое поле с языком по
 * умолчанию: первую версию на другом языке завести было нечем — она
 * получалась лишь переводом уже сохранённой.
 */

test('Новая запись: язык выбирается, подсказка из адреса учитывается', function (): void {
    if ((string) (getenv('TEST_DB_DATABASE') ?: '') === '') {
        skip_test('TEST_DB_* не заданы');
    }
    $saved = $_GET;
    try {
        $_GET = [];
        $html = TranslationGroupHelper::renderSidebarMetaBox('news', []);
        assert_contains('<select id="record_lang" name="lang">', $html, 'у новой записи есть выбор языка');
        assert_not_contains('type="hidden" name="lang"', $html, 'скрытого поля рядом нет — иначе оно спорило бы с выбором');
        assert_contains('value="ru" selected', $html, 'без подсказки выбран основной язык');
        assert_contains('value="uz"', $html, 'другой язык предлагается');

        $_GET = ['lang' => 'uz'];
        $html = TranslationGroupHelper::renderSidebarMetaBox('news', []);
        assert_contains('value="uz" selected', $html, '/create?lang=uz предлагает узбекский');

        $_GET = ['lang' => 'xx'];
        $html = TranslationGroupHelper::renderSidebarMetaBox('news', []);
        assert_contains('value="ru" selected', $html, 'чужой код из адреса сбрасывается к основному');

        $_GET = [];
        $html = TranslationGroupHelper::renderSidebarMetaBox('news', ['lang' => 'uz']);
        assert_contains('value="uz" selected', $html, 'после ошибки формы выбор сохраняется');

        $html = TranslationGroupHelper::renderSidebarMetaBox('news', ['id' => 987654, 'lang' => 'uz']);
        assert_contains('type="hidden" name="lang" value="uz"', $html, 'у сохранённой записи язык не меняется');
        assert_not_contains('name="lang">', $html);
    } finally {
        $_GET = $saved;
    }
});

