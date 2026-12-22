<?php

declare(strict_types=1);

use App\Core\BlockRenderer;
use App\Core\WidgetRenderer;
use App\Models\Widget;

/*
 * Раскладка чтения: заголовок «Текста» слева от абзацев и страница новости
 * без повторов соседних материалов.
 */

function reading_text_block(array $data): string
{
    return BlockRenderer::render(['id' => 463, 'type' => 'text', 'custom_css' => null, 'data' => json_encode(
        $data + ['title' => 'Стратегия', 'content' => '<p>Абзац</p>'],
        JSON_THROW_ON_ERROR
    )])['html'];
}

test('Текст: заголовок слева по умолчанию, настройка возвращает его наверх', function (): void {
    foreach (['default', 'section', 'intro'] as $variant) {
        assert_contains('block-text--title-side', reading_text_block(['variant' => $variant]), $variant);
        assert_not_contains(
            'block-text--title-side',
            reading_text_block(['variant' => $variant, 'title_position' => 'top']),
            $variant . ': над текстом'
        );
    }
    assert_not_contains('block-text--title-side', reading_text_block(['title' => '']), 'без заголовка раскладки нет');
    assert_not_contains(
        'block-text--title-side',
        reading_text_block(['variant' => 'spotlight', 'quote' => 'Слово']),
        'рядом с цитатой вторая колонка занята'
    );
});

test('Текст «С принципами»: с фото заголовок остаётся сверху, без фото пустая рамка не печатается', function (): void {
    $photo = reading_text_block(['variant' => 'intro', 'media_type' => 'image', 'media_image' => '/uploads/public/a.jpg']);
    assert_not_contains('block-text--title-side', $photo);
    assert_contains('block-text__media--image', $photo);
    assert_not_contains('block-text__media', reading_text_block(['variant' => 'intro']));
});

test('Сайдбар: страница пропускает виджет, который уже показывает сама (БД)', function (): void {
    ensure_test_db();
    Widget::create(['sidebar' => 'right', 'lang' => 'ru', 'type' => 'latest_news', 'title' => 'Лента-463', 'data' => ['count' => 3], 'is_active' => 1]);
    Widget::create(['sidebar' => 'right', 'lang' => 'ru', 'type' => 'contacts', 'title' => 'Контакты-463', 'data' => [], 'is_active' => 1]);

    $all = (string) (WidgetRenderer::sidebarFor('right_sidebar', 'ru')['html'] ?? '');
    assert_contains('widget--latest_news', $all);

    $news = (string) (WidgetRenderer::newsSidebar(['sidebar_layout' => 'right_sidebar'], 'ru')['html'] ?? '');
    assert_not_contains('widget--latest_news', $news);
    assert_contains('widget--contacts', $news, 'остальные виджеты на месте');
});
