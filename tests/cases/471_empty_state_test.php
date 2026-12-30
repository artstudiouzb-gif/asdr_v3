<?php

declare(strict_types=1);

use App\Core\BlockRenderer;
use App\Core\EmptyState;

/*
 * Пустое состояние: у раздела — экран с выходом, у блока — строка, и блок из
 * одной такой строки на сайт не выводится.
 */

test('Пустой раздел предлагает выход туда, где материалы есть', function (): void {
    $empty = static fn (array $extra): string => render_view(
        'app/Views/site/_news_list.php',
        $extra + ['items' => [], 'page' => 1, 'pages' => 1, 'category' => '']
    );
    $news = \App\Core\Locale::url('news');
    $home = \App\Core\Locale::url('/');

    assert_contains('href="' . $home . '"', $empty([]), 'из пустой ленты — на главную');
    assert_contains('href="' . $news . '"', $empty(['category' => 'press']), 'из пустой рубрики — во всю ленту');
    assert_contains('href="' . $news . '"', $empty(['year' => 2020]), 'из пустого периода — во всю ленту');
});

test('Пустое состояние экранирует текст и адрес', function (): void {
    $html = EmptyState::section('«<b>x</b>»', '<i>', '/a"b', '<u>');
    assert_not_contains('<b>', $html);
    assert_not_contains('<i>', $html);
    assert_not_contains('<u>', $html);
    assert_contains('/a&quot;b', $html);
});

test('Блок из одного сообщения о пустоте на сайт не выводится', function (): void {
    $block = static fn (int $id, string $type, array $data): array => [
        'id' => $id, 'type' => $type, 'custom_css' => '', 'data' => json_encode($data, JSON_THROW_ON_ERROR),
    ];
    $blocks = [
        $block(901, 'image', []),
        $block(902, 'table', ['title' => '']),
        $block(903, 'contact_cards', ['title' => '', 'items' => []]),
    ];
    assert_not_contains('<section', BlockRenderer::renderPage($blocks)['html']);

    // Свой заголовок — уже содержимое: секция остаётся вместе со строкой.
    $titled = BlockRenderer::renderPage([$block(904, 'contact_cards', ['title' => 'Контакты', 'items' => []])])['html'];
    assert_contains('Контакты', $titled);
    assert_contains(EmptyState::NOTE_CLASS, $titled);

    // Редактор в предпросмотре видит приглашение заполнить.
    BlockRenderer::setPreviewMode(true);
    $preview = BlockRenderer::renderPage($blocks)['html'];
    BlockRenderer::setPreviewMode(false);
    assert_same(3, substr_count($preview, 'пока пуст'));
});

test('Своих классов пустого состояния у блоков и разделов нет', function (): void {
    $own = [];
    foreach (['templates/blocks', 'app/Views/site'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (preg_match_all('/<p class="[^"]*?([a-z-]+__empty)/', (string) file_get_contents((string) $file), $m)) {
                $own = array_merge($own, $m[1]);
            }
        }
    }
    // Подсказка под полем поиска — строка выпадающего списка, а не страницы.
    assert_same(['search-suggest__empty'], array_values(array_unique($own)));
});
