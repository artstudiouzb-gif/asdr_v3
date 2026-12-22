<?php

declare(strict_types=1);

use App\Core\BlockData\Field;

return [
    'news_title' => Field::text('Колонка новостей — заголовок', 'Актуальные новости'),
    'limit' => Field::int('Сколько новостей (1–6)', 1, 6, 3, 'Берутся последние опубликованные новости.'),
    'news_all_text' => Field::text('Новости: «Все …» — текст', 'Все новости'),
    'news_all_url' => Field::url('Новости: «Все …» — URL (пусто = /news)'),
    'docs_title' => Field::text('Колонка документов — заголовок', 'Документы'),
    'docs_all_text' => Field::text('Документы: «Все …» — текст', 'Все документы'),
    'docs_all_url' => Field::url('Документы: «Все …» — URL'),
];
