<?php

declare(strict_types=1);

use App\Core\BlockData\BlockFieldSchema;
use App\Core\BlockData\SubscribeBlockNormalizer;

test('CTA normalizer: сохраняет контракт, цвета и безопасную ссылку', function () {
    $data = BlockFieldSchema::normalize('cta', [
        'title_field' => '  Заголовок  ',
        'text' => '  Описание  ',
        'button_text' => ' Подробнее ',
        'button_url' => ' javascript:alert(1) ',
        'bg_color' => '#AABBCC',
        'text_color' => '#112233',
        'text_color_off' => '1',
        'button_color' => 'bad',
    ], 'ru');

    assert_same([
        'variant' => 'card',
        'split_scheme' => 'light',
        'image_side' => 'right',
        'title' => 'Заголовок',
        'text' => 'Описание',
        'icon_svg' => '',
        'image' => '',
        'image_position' => 'center-center',
        'image_position_mobile' => 'center-center',
        'button_text' => 'Подробнее',
        'button_url' => '',
        'button2_text' => '',
        'button2_url' => '',
        'bg_color' => '#aabbcc',
        'text_color' => '',
        'button_color' => '',
    ], $data);

    assert_same('/about', BlockFieldSchema::normalize('cta', ['button_url' => ' /about '], 'ru')['button_url']);
});

test('CTA normalizer: сохраняет медиа-вариант, изображение и безопасную ссылку', function () {
    $data = BlockFieldSchema::normalize('cta', [
        'variant' => 'media-light',
        'split_scheme' => 'navy',
        'image_side' => 'sideways',
        'title_field' => '  Баннер  ',
        'text' => '  Текст  ',
        'image' => ' /uploads/public/banner.jpg ',
        'image_position' => 'right-top',
        'image_position_mobile' => 'center-bottom',
        'button_text' => ' Открыть ',
        'button_url' => ' https://example.com/page ',
        'button2_text' => ' Как пользоваться ',
        'button2_url' => ' javascript:alert(1) ',
        'bg_color' => '#010203',
        'text_color' => '#A0B0C0',
        'button_color' => '#FFFFFF',
        'button_color_off' => '1',
    ], 'ru');

    assert_same([
        'variant' => 'media-light',
        'split_scheme' => 'navy',
        'image_side' => 'right',
        'title' => 'Баннер',
        'text' => 'Текст',
        'icon_svg' => '',
        'image' => '/uploads/public/banner.jpg',
        'image_position' => 'right-top',
        'image_position_mobile' => 'center-bottom',
        'button_text' => 'Открыть',
        'button_url' => 'https://example.com/page',
        'button2_text' => "Как\u{00A0}пользоваться",
        'button2_url' => '',
        'bg_color' => '#010203',
        'text_color' => '#a0b0c0',
        'button_color' => '',
    ], $data);

    $invalid = BlockFieldSchema::normalize('cta', [
        'variant' => 'unknown',
        'button_url' => "https://example.com/\njavascript:alert(1)",
    ], 'ru');
    assert_same('card', $invalid['variant']);
    assert_same('', $invalid['button_url']);
});

test('CTA: цвет блока и цвет общей секции сохраняются независимо', function () {
    $post = [
        'bg_color' => '#112233',
        'bg_mode' => 'color',
        'section_bg_color' => '#aabbcc',
    ];

    $block = BlockFieldSchema::normalize('cta', $post, 'ru');
    $presentation = \App\Core\BlockData\BlockPresentationNormalizer::normalize($post);

    assert_same('#112233', $block['bg_color'], 'цвет самого CTA не должен перезаписываться цветом секции');
    assert_same('#aabbcc', $presentation['_bg_color'], 'общий фон секции должен сохраняться отдельно');

    $sectionDefault = $post + ['section_bg_color_off' => '1'];
    $blockWithDefaultSection = BlockFieldSchema::normalize('cta', $sectionDefault, 'ru');
    $defaultPresentation = \App\Core\BlockData\BlockPresentationNormalizer::normalize($sectionDefault);
    assert_same('#112233', $blockWithDefaultSection['bg_color'], 'сброс фона секции не должен сбрасывать цвет CTA');
    assert_same('preset', $defaultPresentation['_bg_mode'], 'сброшенный фон секции возвращается к пресету');

    $form = (string) file_get_contents(APP_ROOT . '/app/Views/admin/pages/block_form.php');
    assert_contains("colorField('section_bg_color', \$data['_bg_color']", $form);
    assert_not_contains("colorField('bg_color', \$data['_bg_color']", $form);
});


test('Subscribe normalizer: сохраняет простой текстовый контракт', function () {
    $data = SubscribeBlockNormalizer::normalize([
        'title_field' => '  Подписка  ',
        'text' => '  Получайте новости  ',
        'button_text' => ' Подписаться ',
    ]);
    // Порядок ключей задаёт схема полей (он же порядок полей в форме), поэтому
    // сверяем состав, а не последовательность.
    ksort($data);
    assert_same([
        'button_text' => 'Подписаться',
        'image' => '',
        'note' => '',
        'placeholder' => '',
        'text' => 'Получайте новости',
        'title' => 'Подписка',
        'variant' => 'band',
    ], $data);
});

test('Сбор данных формы: каждый тип отдаёт весь свой набор настроек, чужие поля отброшены', function () {
    foreach (\App\Core\BlockTypeRegistry::types() as $type) {
        $data = \App\Core\BlockData\BlockFormData::collect($type, new \App\Core\InputBag(['лишнее' => 'x']), 'ru');
        assert_true($data !== [], $type . ' сохраняется');
        assert_not_contains('лишнее', implode(',', array_keys($data)), $type);
        // Настройка, которой нет в собранных данных, терялась бы при первом же сохранении.
        $lost = array_diff(array_keys(\App\Core\BlockData\BlockFieldSchema::defaults($type)), array_keys($data));
        assert_same([], array_values($lost), $type . ': настройка объявлена, но не сохраняется');
    }
    assert_same([], \App\Core\BlockData\BlockFormData::collect('нет-такого', new \App\Core\InputBag(['title' => 'x']), 'ru'));

    // Вариант «на фоне» без картинки равен полосе: зависимость одного поля от другого.
    $subscribe = \App\Core\BlockData\BlockFormData::collect('subscribe', new \App\Core\InputBag(['variant' => 'banner']), 'ru');
    assert_same(\App\Core\BlockData\SubscribeBlockNormalizer::normalize(['variant' => 'banner'], 'ru'), $subscribe);
});
