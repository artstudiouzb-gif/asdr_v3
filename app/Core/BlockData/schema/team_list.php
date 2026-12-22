<?php

declare(strict_types=1);

use App\Core\BlockData\Field;

return [
    'title' => Field::text('Заголовок, показываемый на сайте')->named('title_field'),
    'limit' => Field::int(
        'Сколько записей показывать (0 — все)',
        0,
        null,
        0,
        'Блок выводит опубликованные записи раздела «Команда» по порядку сортировки.'
    ),
    'group_by_department' => Field::bool('Группировать по секторам, а внутри — по отделам и группам', false),
];
