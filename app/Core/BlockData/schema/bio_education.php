<?php

declare(strict_types=1);

use App\Core\BlockData\Field;

return [
    'bio_title' => Field::text('Левая колонка — заголовок', 'Биография'),
    'bio_text' => Field::textarea('Вступительный текст'),
    'career_title' => Field::text('Заголовок хронологии', '', '', 'Профессиональный путь'),
    'edu_title' => Field::text('Правая колонка — заголовок', 'Образование'),
    'extra_title' => Field::text('Доп. образование — заголовок', '', '', 'Дополнительное образование'),
    'extra_text' => Field::textarea('Доп. образование — пункты (по одному на строку)'),
    'quote_text' => Field::textarea('Цитата'),
    'quote_author' => Field::text('Автор цитаты'),
];
