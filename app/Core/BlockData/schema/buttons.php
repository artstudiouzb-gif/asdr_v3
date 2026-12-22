<?php

declare(strict_types=1);

use App\Core\BlockData\Field;

return [
    'align' => Field::enum('Выравнивание', [
        'left' => 'Слева',
        'center' => 'По центру',
        'right' => 'Справа',
    ], 'left'),
    'size' => Field::enum('Размер', [
        'normal' => 'Обычный',
        'large' => 'Крупный',
    ], 'normal'),
];
