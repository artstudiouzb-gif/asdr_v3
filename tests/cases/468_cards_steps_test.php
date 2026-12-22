<?php

declare(strict_types=1);

use App\Core\BlockRenderer;

test('«Карточки»: нумерация без иконок — шаги на общей линии', function (): void {
    $render = static function (array $data, string $icon = ''): array {
        $items = [];
        foreach (['План', 'Исполнение', 'Мониторинг', 'Оценка'] as $title) {
            $items[] = ['title' => $title, 'text' => 'Пояснение', 'icon_svg' => $icon];
        }

        return BlockRenderer::render(['id' => 468, 'type' => 'cards_grid', 'custom_css' => '', 'data' => json_encode(
            $data + ['variant' => 'icon', 'card_style' => 'new', 'numbering' => '1', 'items' => $items],
            JSON_THROW_ON_ERROR
        )]);
    };

    $steps = $render([]);
    assert_contains('block-cards--steps', $steps['html']);
    assert_contains('.block-cards--steps .feature-card:not(:last-child)::after', $steps['css']);
    // На телефоне шаги идут цепочкой: полоса вбок спрятала бы следующие.
    assert_not_contains('cards-track--mobile', $steps['html']);

    // С иконками, без номеров и в слайдере вид прежний.
    assert_not_contains('block-cards--steps', $render([], 'target')['html']);
    assert_not_contains('block-cards--steps', $render(['numbering' => ''])['html']);
    assert_not_contains('block-cards--steps', $render(['layout' => 'slider'])['html']);
    // Два ряда — перечень, а не процесс.
    assert_not_contains('block-cards--steps', $render(['columns' => 3])['html']);
    // Без номеров и иконок — список с отметками, а не пустое место над словом.
    $list = $render(['numbering' => '', 'columns' => 2])['html'];
    assert_contains('block-cards--checklist', $list);
    assert_same(4, substr_count($list, 'class="feature-card__check"'));
    assert_not_contains('cards-track--mobile', $list);
    assert_not_contains('block-cards--checklist', $render(['numbering' => ''], 'target')['html']);
    assert_not_contains('block-cards--checklist', $render([])['html']);
    assert_not_contains('block-cards--steps', $render(['card_style' => 'classic'])['html']);
});
