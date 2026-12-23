<?php

declare(strict_types=1);

use App\Core\BlockRenderer;

test('«Карточки»: при четырёх и более в ряд иконка сбоку встаёт над текстом', function (): void {
    $render = static fn (int $count): string => BlockRenderer::render([
        'id' => 469, 'type' => 'cards_grid', 'custom_css' => '',
        'data' => json_encode([
            'variant' => 'icon', 'card_style' => 'classic', 'icon_position' => 'left', 'columns' => (string) $count,
            'items' => array_fill(0, $count, ['title' => 'Критерий', 'text' => 'Пояснение', 'icon_svg' => 'target']),
        ], JSON_THROW_ON_ERROR),
    ])['html'];

    assert_contains('block-cards--icon-pos-top', $render(5));
    assert_contains('block-cards--icon-pos-top', $render(4));
    assert_contains('block-cards--icon-pos-left', $render(3));
});
