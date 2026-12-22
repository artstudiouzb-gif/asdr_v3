<?php

declare(strict_types=1);

use App\Core\BlockData\Field;

return [
    'title' => Field::text('Заголовок, показываемый на сайте')->named('title_field'),
    'layout' => Field::enum('Раскладка', [
        'stack' => 'Одна колонка',
        'split' => 'Две колонки',
    ], 'stack')
    ->variants([
        'stack' => ['qa', 'Заголовок сверху, вопросы под ним — как было'],
        'split' => ['qa+aside', 'Слева закреплены заголовок, пояснение, темы и контакт; вопросы справа'],
    ]),
    'intro' => Field::textarea('Пояснение под заголовком', 'Например: куда обратиться, если ответа нет в списке.')
        ->onlyWhen('layout', ['split'])->group('Колонка слева'),
    'contact_label' => Field::text('Подпись контакта', '', '', 'Приёмная')
        ->onlyWhen('layout', ['split'])->group('Колонка слева'),
    'contact_value' => Field::text('Телефон или адрес почты', '', 'Телефон и почта становятся ссылками сами.')
        ->onlyWhen('layout', ['split'])->group('Колонка слева'),
    'contact_link_text' => Field::text('Текст ссылки', '', '', 'Форма обращения')
        ->onlyWhen('layout', ['split'])->group('Колонка слева'),
    'contact_link_url' => Field::url('Адрес ссылки')
        ->onlyWhen('layout', ['split'])->group('Колонка слева'),
    'panel' => Field::enum('Подложка вопросов', [
        'auto' => 'Как в «Дизайне»',
        'card' => 'Карточка — фон, рамка и тень',
        'none' => 'Без подложки — вопросы разделяет линейка',
    ], 'auto', 'Вопросы и ответы — это текст: подложка под каждым вопросом читается как список кнопок.'),
    'search_enabled' => Field::bool('Показывать поиск, если вопросов четыре или больше', true),
    'single_open' => Field::bool('Одновременно открывать только один ответ', false),
];
