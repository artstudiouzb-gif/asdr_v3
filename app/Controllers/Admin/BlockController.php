<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\BlockConversion;
use App\Core\BlockData\BlockFieldSchema;
use App\Core\BlockData\BlockPresentationNormalizer;
use App\Core\BlockData\ContactCardsBlockNormalizer;
use App\Core\BlockData\CountersBlockNormalizer;
use App\Core\BlockData\FaqBlockNormalizer;
use App\Core\BlockData\HeroBlockNormalizer;
use App\Core\BlockData\SubscribeBlockNormalizer;
use App\Core\BlockData\TestimonialsBlockNormalizer;
use App\Core\BlockTypeRegistry;
use App\Core\BlockVersioning;
use App\Core\ConcurrencyException;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;
use App\Core\TextProcessor;
use App\Models\Block;
use App\Models\BlockRevision;
use App\Models\FormDef;
use App\Models\Language;
use App\Models\Page;
use App\Models\Widget;

final class BlockController
{
    /** @param array<string, string> $params */
    public function store(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $pageId = (int) $params['id'];
        $page = Page::findById($pageId);
        if (!$page) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $type = Input::post()->raw('type');
        $lang = Input::post()->raw('block_lang', Language::defaultCode());
        if (!Language::isActive($lang)) {
            $lang = Language::defaultCode();
        }

        if (!BlockTypeRegistry::has($type)) {
            Flash::error('Неизвестный тип блока.');
            Redirect::to(\App\Core\BlockOwner::editUrl($pageId, $lang));
        }

        // Блок сырого HTML может создавать только супер-администратор.
        if ($type === 'html' && !Auth::isSuperAdmin()) {
            Flash::error('Блок «HTML-код» доступен только супер-администратору.');
            Redirect::to(\App\Core\BlockOwner::editUrl($pageId, $lang));
        }

        // Вложенность в контейнер (колонки, вкладки): блок добавляется внутрь,
        // если пришли parent_block_id + column_index (номер колонки/вкладки).
        $parentBlockId = null;
        $columnIndex = 0;
        $redirectTo = \App\Core\BlockOwner::editUrl($pageId, $lang);
        if (Input::post()->bool('parent_block_id')) {
            $parent = Block::findById(Input::post()->int('parent_block_id'));
            if (!$parent || (int) $parent['page_id'] !== $pageId
                || !BlockTypeRegistry::isContainer((string) $parent['type'])
            ) {
                Flash::error('Некорректный родительский блок.');
                Redirect::to($redirectTo);
            }
            // Запрет контейнера в контейнере.
            if (BlockTypeRegistry::isContainer($type)) {
                Flash::error('Блок «' . (BlockTypeRegistry::TYPE_LABELS[$type] ?? $type)
                    . '» нельзя вкладывать в колонки или вкладки.');
                Redirect::to($redirectTo);
            }
            $parentBlockId = (int) $parent['id'];
            $columnIndex = max(0, Input::post()->int('column_index'));
        }

        // Новый блок приходит с образцом наполнения: пустой блок не объясняет,
        // из чего он состоит, и редактор видит на странице пустое место.
        $title = Input::post()->str('title');
        $sample = \App\Core\BlockSamples::for($type, $lang);
        // Блок формы без выбранной формы показывает заглушку. Если на сайте
        // формы уже есть, подставляем первую — блок сразу рабочий.
        if ($type === 'form') {
            $firstForm = FormDef::all()[0] ?? null;
            if ($firstForm !== null) {
                $sample['form_id'] = (int) $firstForm['id'];
            }
        }
        // Оформление по умолчанию: появление при прокрутке у всех блоков, кроме
        // первого на странице и вложенных (см. newBlockPresentation).
        $presentation = \App\Core\BlockData\BlockPresentationNormalizer::newBlockPresentation(
            $parentBlockId === null && Block::forPage($pageId, $lang) === [],
            $parentBlockId !== null
        );

        $blockId = Block::create(
            $pageId,
            $lang,
            $type,
            $title !== '' ? $title : null,
            array_merge(BlockTypeRegistry::defaultsFor($type), $sample, $presentation),
            '',
            $parentBlockId,
            $columnIndex
        );
        \App\Core\Cache::clearPageCache($pageId);

        Flash::success($sample !== []
            ? 'Блок добавлен с примером наполнения — замените тексты своими.'
            : 'Блок добавлен. Заполните его содержимое.');
        Redirect::to('/admin/blocks/' . $blockId . '/edit');
    }

    /** @param array<string, string> $params */
    public function edit(array $params): void
    {
        Auth::requireLogin();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $data = json_decode((string) $block['data'], true) ?: [];

        View::render('admin/pages/block_form', [
            'block' => $block,
            'data' => $data,
            'forms' => $block['type'] === 'form' ? FormDef::all() : [],
            'departments' => self::departmentsFor((string) $block['type']),
            'widgets' => $block['type'] === 'bio_education' ? Widget::all() : [],
        ]);
    }

    /** @param array<string, string> $params */
    public function update(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $title = Input::post()->str('title');
        // Кастомный CSS может менять только супер-администратор; для редактора
        // сохраняем прежнее значение независимо от присланных данных.
        $customCss = Auth::isSuperAdmin()
            ? Input::post()->raw('custom_css')
            : (string) ($block['custom_css'] ?? '');
        $locale = ((string) $block['lang'] === 'en') ? 'en' : 'ru';
        $data = $this->collectData($block['type'], $locale);
        // Создавать блок «HTML-код» может только супер-администратор — значит и
        // переписывать разметку уже созданного тоже: иначе запрет обходится
        // редактированием блока, добавленного кем-то другим.
        if ((string) $block['type'] === 'html' && !Auth::isSuperAdmin()) {
            $stored = json_decode((string) $block['data'], true);
            $data['html'] = (string) (is_array($stored) ? ($stored['html'] ?? '') : '');
        }
        $data = array_merge($data, BlockPresentationNormalizer::normalize(Input::post()->all()));

        // Перевёрнутое окно молча не чиним: блок и правда не покажется никогда —
        // честнее предупредить, чем угадывать намерение редактора.
        if (BlockPresentationNormalizer::hasInvalidVisibilityWindow($data)) {
            Flash::error('Условия показа: дата окончания не позже даты начала — блок не будет показан. Проверьте даты.');
        }

        $expectedVersion = Input::post()->int('expected_lock_version');
        try {
            BlockVersioning::updateWithSnapshot(
                $block,
                $title !== '' ? $title : null,
                $data,
                $customCss,
                Auth::id(),
                $expectedVersion
            );
        } catch (ConcurrencyException) {
            $block = Block::findById((int) $block['id']) ?? $block;
            View::render('admin/pages/block_form', [
                'block' => $block,
                'data' => json_decode((string) $block['data'], true) ?: [],
                'forms' => $block['type'] === 'form' ? FormDef::all() : [],
                'departments' => self::departmentsFor((string) $block['type']),
                'widgets' => $block['type'] === 'bio_education' ? Widget::all() : [],
                'error' => 'Блок уже был изменён в другой вкладке или другим пользователем. Текущие данные перезагружены; восстановите локальный черновик и проверьте изменения.',
            ]);
            return;
        }
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        Flash::success('Блок сохранён.');

        // Заполненное, но нерабочее — говорим сразу, а не оставляем редактора
        // выяснять это, открыв сайт и не найдя своего текста.
        foreach (\App\Core\BlockHints::forBlock((string) $block['type'], $data) as $hint) {
            Flash::error($hint);
        }
        if (\App\Core\BlockHints::rendersEmpty([
            'id' => (int) $block['id'],
            'type' => (string) $block['type'],
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'custom_css' => '',
        ])) {
            Flash::error('Блок пока пуст и на сайте не показывается — заполните его поля.');
        }
        // После сохранения редактор продолжает работу с тем же блоком.
        // Возврат к странице/проекту — отдельная явная кнопка в форме; если
        // отправлять туда автоматически, для следующей правки приходится
        // снова искать блок в длинном списке. Параметр нужен скрипту формы,
        // чтобы удалить уже сохранённый локальный черновик.
        Redirect::to('/admin/blocks/' . (int) $block['id'] . '/edit?draft_saved=block%3A' . (int) $block['id']);
    }

    /**
     * История версий блока (группа 5.1).
     * @param array<string, string> $params
     */
    public function revisions(array $params): void
    {
        Auth::requireLogin();
        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        View::render('admin/blocks/revisions', [
            'block' => $block,
            'revisions' => BlockRevision::forBlock((int) $block['id']),
            'backUrl' => $this->pageEditUrl($block),
        ]);
    }

    /**
     * Восстановление блока из ревизии (создаёт новую ревизию, группа 5.1).
     * @param array<string, string> $params
     */
    public function restoreRevision(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }
        $rev = BlockRevision::findById(Input::post()->int('revision_id'));
        if (!$rev || (int) $rev['block_id'] !== (int) $block['id']) {
            Flash::error('Ревизия не найдена.');
            Redirect::to('/admin/blocks/' . (int) $block['id'] . '/revisions');
        }

        // custom_css трогает только супер-админ; редактору оставляем текущий.
        $customCss = Auth::isSuperAdmin()
            ? ($rev['custom_css'] !== null ? (string) $rev['custom_css'] : '')
            : (string) ($block['custom_css'] ?? '');

        $revData = json_decode((string) $rev['data'], true) ?: [];
        // Версия, снятая до смены типа, возвращает и тип: данные «Карточек»
        // в блоке «Контактов» не отрисовал бы ни один шаблон.
        $revType = (string) ($rev['type'] ?? '');
        $restoreType = $revType !== '' && $revType !== (string) $block['type'] && BlockTypeRegistry::has($revType)
            ? $revType
            : null;
        // Разметку блока «HTML-код» правит только супер-админ — откат версии
        // не должен становиться обходным путём.
        if ((string) $block['type'] === 'html' && !Auth::isSuperAdmin()) {
            $stored = json_decode((string) $block['data'], true);
            $revData['html'] = (string) (is_array($stored) ? ($stored['html'] ?? '') : '');
        }

        $expectedVersion = Input::post()->int('expected_lock_version', (int) ($block['lock_version'] ?? 1));
        try {
            BlockVersioning::updateWithSnapshot(
                $block,
                $rev['title'] !== null ? (string) $rev['title'] : null,
                $revData,
                $customCss,
                Auth::id(),
                $expectedVersion,
                $restoreType
            );
        } catch (ConcurrencyException) {
            Flash::error('Блок уже изменился после открытия истории. Проверьте свежую версию и повторите восстановление.');
            Redirect::to('/admin/blocks/' . (int) $block['id'] . '/revisions');
        }
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        Flash::success('Блок восстановлен из выбранной версии.');
        Redirect::to($this->pageEditUrl($block));
    }

    /**
     * Ручной список блока «Документы» — записями каталога, а блок — на каталог.
     * Файлы не копируются: запись ссылается на тот же файл. Ручной список в
     * данных блока остаётся — к нему возвращаются одним переключением.
     *
     * @param array<string, string> $params
     */
    public function toCatalog(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if ($block === null || (string) $block['type'] !== 'docs_list') {
            http_response_code(404);
            View::render('errors/404');
            return;
        }
        $editUrl = '/admin/blocks/' . (int) $block['id'] . '/edit';
        $input = \App\Core\Input::post();
        $typeId = $input->int('catalog_type', 0, 0);
        $stored = json_decode((string) $block['data'], true);
        $data = is_array($stored) ? $stored : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            Flash::error('В ручном списке блока нет документов — переносить нечего.');
            \App\Core\Redirect::to($editUrl);
        }

        try {
            $result = \App\Core\DocumentsToCatalog::run($typeId, $items);
        } catch (\InvalidArgumentException $e) {
            Flash::error($e->getMessage());
            \App\Core\Redirect::to($editUrl);
        }

        $data['content_type'] = $typeId;
        try {
            BlockVersioning::updateWithSnapshot(
                $block,
                $block['title'] !== null ? (string) $block['title'] : null,
                $data,
                (string) ($block['custom_css'] ?? ''),
                Auth::id(),
                $input->int('expected_lock_version', (int) ($block['lock_version'] ?? 1), 0)
            );
        } catch (ConcurrencyException) {
            Flash::error('Документы перенесены в каталог, но блок изменился в другой вкладке — выберите каталог в поле «Откуда брать документы» сами.');
            \App\Core\Redirect::to($editUrl);
        }
        // Записи каталога видны в блоках на любых страницах.
        \App\Core\Cache::forgetPrefix('page:');

        $message = 'Перенесено в каталог: ' . $result['created'] . '.';
        if ($result['skipped'] > 0) {
            $message .= ' Уже были в каталоге: ' . $result['skipped'] . '.';
        }
        Flash::success($message . ' Блок теперь выводит каталог; ручной список сохранён.');
        if ($result['notes'] !== []) {
            Flash::error('Не перенесено: ' . implode(', ', $result['notes']) . '.');
        }
        \App\Core\Redirect::to($editUrl);
    }

    /**
     * Смена типа собранного блока (BlockConversion). Прежняя версия уходит в
     * историю вместе с типом, поэтому откат возвращает блок целиком.
     *
     * @param array<string, string> $params
     */
    public function convert(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }
        $from = (string) $block['type'];
        $to = Input::post()->raw('to');
        $editUrl = '/admin/blocks/' . (int) $block['id'] . '/edit';
        if (!BlockConversion::allowed($from, $to)) {
            Flash::error('Этот блок нельзя сменить на выбранный тип.');
            Redirect::to($editUrl);
        }

        $stored = json_decode((string) $block['data'], true);
        $locale = ((string) $block['lang'] === 'en') ? 'en' : 'ru';
        $data = BlockConversion::convert($from, $to, is_array($stored) ? $stored : [], $locale);

        try {
            BlockVersioning::updateWithSnapshot(
                $block,
                $block['title'] !== null ? (string) $block['title'] : null,
                $data,
                (string) ($block['custom_css'] ?? ''),
                Auth::id(),
                Input::post()->int('expected_lock_version', (int) ($block['lock_version'] ?? 1)),
                $to
            );
        } catch (ConcurrencyException) {
            Flash::error('Блок уже изменился в другой вкладке. Проверьте свежую версию и повторите смену типа.');
            Redirect::to($editUrl);
        }
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        $labels = BlockTypeRegistry::editorLabels();
        Flash::success('Тип блока сменён на «' . ($labels[$to] ?? $to) . '». Прежний вид — в «Истории изменений».');
        Redirect::to($editUrl);
    }

    /** @param array<string, string> $params */
    public function destroy(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        Block::delete((int) $block['id']);
        \App\Core\Cache::clearPageCache((int) $block['page_id']);
        Flash::success('Блок удалён.');
        Redirect::to($this->pageEditUrl($block));
    }

    /**
     * Копия блока — сразу за оригиналом, в той же ячейке. Перенести её в
     * соседнюю колонку можно кнопкой «Переместить» или перетаскиванием.
     *
     * @param array<string, string> $params
     */
    public function duplicate(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        $copyId = $block !== null ? Block::duplicate((int) $block['id']) : null;
        if ($block === null || $copyId === null) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        \App\Core\Cache::clearPageCache((int) $block['page_id']);
        Flash::success('Блок скопирован: копия стоит сразу за оригиналом.');
        \App\Core\Redirect::to($this->pageEditUrl($block));
    }

    /** AJAX-сохранение нового порядка блоков (drag-and-drop, задача 134). */
    public function reorder(): void
    {
        Auth::requireLogin();
        header('Content-Type: application/json; charset=UTF-8');

        if (!Csrf::verify(Input::post()->raw('csrf_token'))) {
            http_response_code(419);
            echo json_encode(['ok' => false, 'error' => 'CSRF']);
            return;
        }

        $pageId = Input::post()->int('page_id');
        $lang = Input::post()->raw('block_lang', Language::defaultCode());
        if (!Language::isActive($lang)) {
            $lang = Language::defaultCode();
        }
        $order = array_map('intval', Input::post()->array('order'));

        if ($pageId <= 0 || $order === []) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad params']);
            return;
        }

        Block::reorder($pageId, $lang, $order);
        \App\Core\Cache::clearPageCache($pageId);

        echo json_encode(['ok' => true]);
    }

    /**
     * Перенос готового блока в колонку или вкладку контейнера, между ними и
     * обратно на страницу. Цель приходит строкой: «0» — верхний уровень,
     * «<id контейнера>:<номер ячейки>» — ячейка. Перетаскивание шлёт ещё и
     * порядок места назначения (order[]) и ждёт JSON; форма «Переместить в…»
     * (клавиатура, без JavaScript) ставит блок в конец и получает редирект.
     *
     * @param array<string, string> $params
     */
    public function place(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $input = \App\Core\Input::post();
        $json = $input->str('format', '', 8) === 'json';
        $block = Block::findById((int) $params['id']);
        if ($block === null) {
            $this->placeResult($json, '/admin/pages', 'Блок не найден.', 404);
            return;
        }

        $target = $input->str('target', '', 32);
        $parent = null;
        $columnIndex = 0;
        $error = null;
        if (preg_match('/^(\d+):(\d+)$/', $target, $m) === 1) {
            $parent = Block::findById((int) $m[1]);
            $columnIndex = (int) $m[2];
            if ($parent === null) {
                $error = 'Колонок или вкладок, куда переносится блок, больше нет.';
            }
        } elseif ($target !== '0') {
            $error = 'Не указано, куда переместить блок.';
        }
        $error ??= Block::placementError($block, $parent, $columnIndex);
        if ($error !== null) {
            $this->placeResult($json, $this->pageEditUrl($block), $error, 422);
            return;
        }

        Block::place((int) $block['id'], $parent !== null ? (int) $parent['id'] : null, $columnIndex, $input->ids('order'));
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        $this->placeResult($json, $this->pageEditUrl($block), null, 200, $parent === null ? 'Блок вынесен на страницу.' : 'Блок перемещён.');
    }

    private function placeResult(bool $json, string $back, ?string $error, int $status, string $success = ''): void
    {
        if ($json) {
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        if ($error === null) {
            Flash::success($success);
        } else {
            Flash::error($error);
        }
        \App\Core\Redirect::to($back);
    }

    /** @param array<string, string> $params */
    public function move(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $lang = (string) $block['lang'];
        $direction = Input::post()->raw('direction', '');
        if ($direction === 'up') {
            Block::moveUp((int) $block['id'], (int) $block['page_id'], $lang);
        } elseif ($direction === 'down') {
            Block::moveDown((int) $block['id'], (int) $block['page_id'], $lang);
        }
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        Redirect::to($this->pageEditUrl($block));
    }

    /**
     * Включение/отключение вывода блока на сайте (без удаления).
     * @param array<string, string> $params
     */
    public function toggle(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $block = Block::findById((int) $params['id']);
        if (!$block) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $newState = (int) ($block['is_active'] ?? 1) !== 1;
        Block::setActive((int) $block['id'], $newState);
        \App\Core\Cache::clearPageCache((int) $block['page_id']);

        Flash::success($newState ? 'Блок включён и снова выводится на сайте.' : 'Блок отключён — он скрыт на сайте, но сохранён.');
        Redirect::to($this->pageEditUrl($block));
    }

    private function pageEditUrl(array $block): string
    {
        return \App\Core\BlockOwner::editUrl((int) $block['page_id'], (string) $block['lang']);
    }

    private function collectData(string $type, string $locale = 'ru'): array
    {
        switch ($type) {
            case 'text':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemTitle = trim((string) ($item['title'] ?? ''));
                    if ($itemTitle === '') {
                        continue;
                    }
                    $items[] = [
                        'icon_svg' => \App\Core\Icon::cleanName($item['icon_svg'] ?? ''),
                        'title' => TextProcessor::typographPlain($itemTitle, $locale),
                    ];
                }
                $textData = BlockFieldSchema::normalize('text', Input::post()->all(), $locale);
                $mediaType = Input::post()->raw('media_type', 'none');
                $mediaType = in_array($mediaType, ['none', 'image', 'video', 'youtube'], true)
                    ? $mediaType
                    : 'none';
                $mediaVideo = \App\Core\BlockData\BlockDataInput::safeMedia(Input::post()->raw('media_video', ''));
                $mediaYoutube = Input::post()->str('media_youtube');
                // Тип медиа не выбран — выводим его из заполненного поля: у
                // вводного блока справа то, что редактор туда положил.
                if ($mediaType === 'none') {
                    if (\App\Core\Video::youtubeId($mediaYoutube) !== null) {
                        $mediaType = 'youtube';
                    } elseif ($mediaVideo !== '') {
                        $mediaType = 'video';
                    } elseif ($textData['media_image'] !== '') {
                        $mediaType = 'image';
                    }
                }
                // Мимо схемы — только то, что схема не выражает (см. EXTRA).
                return array_merge($textData, [
                    'items' => $items,
                    'media_type' => $mediaType,
                    'media_video' => $mediaVideo,
                    'media_youtube' => \App\Core\Video::youtubeId($mediaYoutube) !== null ? $mediaYoutube : '',
                    // Символ набирается редактором: подрезаем до одного знака —
                    // в углу карточки стоит кавычка, а не строка текста.
                    'quote_mark_text' => Input::post()->str('quote_mark_text', '', 2),
                ]);
            case 'html':
                // Даже супер-администратор сохраняет только безопасную
                // разметку: скрипты, inline-стили, on* и опасные URI запрещены.
                $rawHtml = Input::post()->raw('html');
                return [
                    'html' => \App\Core\HtmlSanitizer::sanitize($rawHtml),
                ];
            case 'cta':
                return BlockFieldSchema::normalize('cta', Input::post()->all(), $locale);
            case 'slider':
                $slides = [];
                foreach (Input::post()->array('slides') as $slide) {
                    $image = trim((string) ($slide['image'] ?? ''));
                    if ($image === '') {
                        continue;
                    }
                    $slideUrl = trim((string) ($slide['url'] ?? ''));
                    $slides[] = [
                        'image' => $image,
                        'alt' => trim((string) ($slide['alt'] ?? '')),
                        'caption' => trim((string) ($slide['caption'] ?? '')),
                        'url' => ($slideUrl !== '' && \App\Core\UrlGuard::isSafeLink($slideUrl)) ? $slideUrl : '',
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('slider', Input::post()->all(), $locale),
                    ['slides' => $slides]
                );
            case 'form':
                $formId = Input::post()->int('form_id');
                return array_merge(
                    BlockFieldSchema::normalize('form', Input::post()->all(), $locale),
                    // Форма — ссылка на запись в БД, поэтому мимо схемы.
                    ['form_id' => $formId > 0 ? $formId : null]
                );
            case 'columns':
                $columnsData = BlockFieldSchema::normalize('columns', Input::post()->all(), $locale);
                // Ширина колонок идёт мимо схемы: список допустимых пропорций
                // свой у каждого числа колонок, то есть значение зависит от
                // соседнего поля.
                $columnsData['ratio'] = \App\Core\ColumnRatio::normalize(
                    Input::post()->raw('ratio'),
                    (int) $columnsData['columns']
                );
                return $columnsData;
            case 'tabs':
                // Содержимое вкладок — вложенные блоки, здесь только подписи.
                $tabItems = [];
                foreach (Input::post()->array('items') as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $tabTitle = \App\Core\BlockData\BlockDataInput::plain($item, 'title', $locale);
                    if ($tabTitle === '') {
                        continue;
                    }
                    $tabItems[] = [
                        'title' => $tabTitle,
                        'icon' => \App\Core\Icon::cleanName($item['icon'] ?? ''),
                        'text' => \App\Core\BlockData\BlockDataInput::plain($item, 'text', $locale),
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('tabs', Input::post()->all(), $locale),
                    ['items' => array_slice($tabItems, 0, 10)]
                );
            case 'testimonials':
                return TestimonialsBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'collage':
                return \App\Core\BlockData\CollageBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'table':
                return BlockFieldSchema::normalize('table', Input::post()->all(), $locale);
            case 'image':
                return BlockFieldSchema::normalize('image', Input::post()->all(), $locale);
            case 'embed':
                return BlockFieldSchema::normalize('embed', Input::post()->all(), $locale);
            case 'instagram_feed':
                return BlockFieldSchema::normalize('instagram_feed', Input::post()->all(), $locale);
            case 'chart':
                return BlockFieldSchema::normalize('chart', Input::post()->all(), $locale);
            case 'divider':
                return BlockFieldSchema::normalize('divider', Input::post()->all(), $locale);
            case 'buttons':
                return \App\Core\BlockData\ButtonsBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'counters':
                return CountersBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'team_list':
                return array_merge(
                    BlockFieldSchema::normalize('team_list', Input::post()->all(), $locale),
                    // Сектор — ссылка на запись в БД, поэтому мимо схемы.
                    ['department' => Input::post()->str('department')]
                );
            case 'projects_list':
                return BlockFieldSchema::normalize('projects_list', Input::post()->all(), $locale);
            case 'news_latest':
                return array_merge(
                    BlockFieldSchema::normalize('news_latest', Input::post()->all(), $locale),
                    ['category' => max(0, Input::post()->int('category'))]
                );
            case 'partners':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    $logo = trim((string) ($item['logo'] ?? ''));
                    if ($logo === '') {
                        continue;
                    }
                    $url = trim((string) ($item['url'] ?? ''));
                    if ($url !== '' && !\App\Core\UrlGuard::isSafeLink($url)) {
                        $url = '';
                    }
                    $items[] = [
                        'logo' => $logo,
                        'name' => trim((string) ($item['name'] ?? '')),
                        'url' => $url,
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('partners', Input::post()->all(), $locale),
                    ['items' => $items]
                );
            case 'subscribe':
                return SubscribeBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'faq':
                return FaqBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'contact_cards':
                return ContactCardsBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'hero':
                return HeroBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'cards_grid':
            case 'media_gallery':
                $collected = \App\Core\BlockData\CardsGridBlockNormalizer::normalize(Input::post()->all(), $locale, $type);
                // Проекты собираются с обложками, поэтому вариант без фото им
                // не подходит; но выбор между текстом на фото и текстом под ним
                // остаётся за редактором. Это зависимость одного поля от
                // другого — схема такое не выражает.
                if (($collected['source'] ?? '') === 'projects'
                    && !in_array($collected['variant'] ?? '', ['image', 'image_below'], true)
                ) {
                    $collected['variant'] = 'image';
                }
                return $collected;
            case 'news_feature':
                return array_merge(
                    BlockFieldSchema::normalize('news_feature', Input::post()->all(), $locale),
                    ['category' => max(0, Input::post()->int('category'))]
                );
            case 'news_docs':
                $docs = [];
                foreach (Input::post()->array('docs') as $doc) {
                    $docTitle = trim((string) ($doc['title'] ?? ''));
                    if ($docTitle === '') {
                        continue;
                    }
                    $url = trim((string) ($doc['url'] ?? ''));
                    if ($url !== '' && !\App\Core\UrlGuard::isSafeLink($url)) {
                        $url = '';
                    }
                    $docs[] = [
                        'title' => TextProcessor::typographPlain($docTitle, $locale),
                        'meta' => trim((string) ($doc['meta'] ?? '')),
                        'url' => $url,
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('news_docs', Input::post()->all(), $locale),
                    [
                        'category' => max(0, Input::post()->int('category')),
                        'docs' => $docs,
                    ]
                );
            case 'icon_text':
                return \App\Core\BlockData\IconTextBlockNormalizer::normalize(Input::post()->all(), $locale);
            case 'leader_card':
                $facts = [];
                foreach (Input::post()->array('items') as $item) {
                    $label = trim((string) ($item['label'] ?? ''));
                    $value = trim((string) ($item['value'] ?? ''));
                    if ($label === '' && $value === '') {
                        continue;
                    }
                    $facts[] = [
                        'icon_svg' => \App\Core\Icon::cleanName($item['icon_svg'] ?? ''),
                        'label' => TextProcessor::typographPlain($label, $locale),
                        'value' => TextProcessor::typographPlain($value, $locale),
                    ];
                }

                return array_merge(
                    BlockFieldSchema::normalize('leader_card', Input::post()->all(), $locale),
                    ['items' => $facts]
                );
            case 'bio_education':
                $collect = static function (string $key, array $fields) use ($locale): array {
                    $rows = [];
                    foreach (Input::post()->array($key) as $row) {
                        $vals = [];
                        $empty = true;
                        foreach ($fields as $f) {
                            $v = trim((string) ($row[$f] ?? ''));
                            if ($v !== '') {
                                $empty = false;
                            }
                            $vals[$f] = $f === 'years' ? $v : TextProcessor::typographPlain($v, $locale);
                        }
                        if (!$empty) {
                            $rows[] = $vals;
                        }
                    }
                    return $rows;
                };
                $collectWidgetIds = static function (string $key): array {
                    $ids = [];
                    foreach (Input::post()->array($key) as $rawId) {
                        if (!is_scalar($rawId)) {
                            continue;
                        }
                        $id = (int) $rawId;
                        if ($id > 0 && !in_array($id, $ids, true)) {
                            $ids[] = $id;
                        }
                        if (count($ids) >= 12) {
                            break;
                        }
                    }
                    return $ids;
                };
                $widgetsBefore = $collectWidgetIds('widgets_before');
                $widgetsAfter = array_values(array_diff(
                    $collectWidgetIds('widgets_after'),
                    $widgetsBefore
                ));
                return array_merge(
                    BlockFieldSchema::normalize('bio_education', Input::post()->all(), $locale),
                    [
                        'career' => $collect('career', ['years', 'text']),
                        'edu_items' => $collect('edu_items', ['years', 'title', 'org']),
                        'widgets_before' => $widgetsBefore,
                        'widgets_after' => $widgetsAfter,
                    ]
                );
            case 'anchor_nav':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    $label = trim((string) ($item['label'] ?? ''));
                    $url = trim((string) ($item['url'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    // Разрешаем якоря #... и обычные безопасные ссылки.
                    if ($url !== '' && $url[0] !== '#' && !\App\Core\UrlGuard::isSafeLink($url)) {
                        $url = '';
                    }
                    $items[] = ['label' => TextProcessor::typographPlain($label, $locale), 'url' => $url !== '' ? $url : '#'];
                }
                return array_merge(
                    BlockFieldSchema::normalize('anchor_nav', Input::post()->all(), $locale),
                    ['items' => $items]
                );
            case 'stages':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    $year = trim((string) ($item['year'] ?? ''));
                    $itemTitle = trim((string) ($item['title'] ?? ''));
                    $itemText = trim((string) ($item['text'] ?? ''));
                    // Событие вертикального списка состоит из года и описания —
                    // заголовка у него может не быть вовсе, и проверка «год или
                    // заголовок» выбрасывала бы такие строки молча.
                    if ($year === '' && $itemTitle === '' && $itemText === '') {
                        continue;
                    }
                    $items[] = [
                        'year' => $year,
                        'stage' => trim((string) ($item['stage'] ?? '')),
                        'title' => TextProcessor::typographPlain($itemTitle, $locale),
                        // Текст события — короткая разметка мини-редактора: абзацы,
                        // выделение, ссылка и списки (тот же набор, что у лида).
                        'text' => TextProcessor::process(\App\Core\HtmlSanitizer::sanitizeLead($itemText), $locale),
                        'status' => in_array($item['status'] ?? '', ['done', 'active', 'planned'], true) ? $item['status'] : 'planned',
                        'status_text' => trim((string) ($item['status_text'] ?? '')),
                        'url' => \App\Core\BlockData\BlockDataInput::safeLink($item['url'] ?? ''),
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('stages', Input::post()->all(), $locale),
                    ['items' => $items]
                );
            case 'text_image':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    $label = trim((string) ($item['label'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    $iconSvg = \App\Core\Icon::cleanName($item['icon_svg'] ?? '');
                    $items[] = ['icon_svg' => $iconSvg, 'label' => TextProcessor::typographPlain($label, $locale)];
                }
                return array_merge(
                    BlockFieldSchema::normalize('text_image', Input::post()->all(), $locale),
                    ['items' => $items]
                );
            case 'docs_list':
                $items = [];
                foreach (Input::post()->array('items') as $item) {
                    $itemTitle = trim((string) ($item['title'] ?? ''));
                    if ($itemTitle === '') {
                        continue;
                    }
                    $url = trim((string) ($item['url'] ?? ''));
                    if ($url !== '' && !\App\Core\UrlGuard::isSafeLink($url)) {
                        $url = '';
                    }
                    $cover = trim((string) ($item['cover'] ?? ''));
                    if ($cover !== '' && !\App\Core\UrlGuard::isSafeMedia($cover)) {
                        $cover = '';
                    }
                    // Версии файла по языкам: только активные языки и только
                    // безопасные адреса. Пустые не храним — «нет перевода» и
                    // «пустая строка» на выводе значат одно и то же.
                    $files = [];
                    $fileLabels = [];
                    $sentFiles = is_array($item['files'] ?? null) ? $item['files'] : [];
                    $sentLabels = is_array($item['file_labels'] ?? null) ? $item['file_labels'] : [];
                    foreach (\App\Models\Language::activeCodes() as $code) {
                        $fileUrl = trim((string) ($sentFiles[$code] ?? ''));
                        if ($fileUrl !== '' && \App\Core\UrlGuard::isSafeLink($fileUrl)) {
                            $files[$code] = $fileUrl;
                            // Название ссылки без файла не храним: подписывать нечего.
                            $fileLabel = self::linkLabel($sentLabels[$code] ?? '');
                            if ($fileLabel !== '') {
                                $fileLabels[$code] = $fileLabel;
                            }
                        }
                    }
                    $description = trim((string) ($item['description'] ?? ''));
                    $items[] = [
                        'title' => TextProcessor::typographPlain($itemTitle, $locale),
                        // Описание из мини-редактора: та же разметка, что у
                        // лида (абзацы, выделение, списки, ссылки).
                        'description' => $description !== ''
                            ? TextProcessor::process(\App\Core\HtmlSanitizer::sanitizeLead($description), $locale)
                            : '',
                        'cover' => $cover,
                        'meta' => trim((string) ($item['meta'] ?? '')),
                        'url' => $url,
                        'link_label' => $url !== '' ? self::linkLabel($item['link_label'] ?? '') : '',
                        'files' => $files,
                        'file_labels' => $fileLabels,
                        // Реквизиты акта: показываются только в варианте
                        // «Правовые акты», в остальных лежат про запас.
                        'number' => trim((string) ($item['number'] ?? '')),
                        'date' => trim((string) ($item['date'] ?? '')),
                        // Дата добавления: новому документу форма подставляет
                        // сегодняшнюю, редактор правит её календарём. Пусто —
                        // дата на сайте не выводится.
                        'added' => \App\Core\DocumentPresenter::isoDate($item['added'] ?? ''),
                        // Пусто — как в настройке блока.
                        'open_as' => in_array($item['open_as'] ?? '', \App\Core\PdfViewer::VIEWS, true) ? (string) $item['open_as'] : '',
                    ];
                }
                return array_merge(
                    BlockFieldSchema::normalize('docs_list', Input::post()->all(), $locale),
                    ['items' => $items, 'content_type' => \App\Core\Input::post()->int('content_type', 0, 0)]
                );
            case 'map_point':
                return array_merge(
                    BlockFieldSchema::normalize('map_point', Input::post()->all(), $locale),
                    // Адрес карты принимается и ссылкой, и целым тегом <iframe>.
                    ['embed_url' => \App\Core\MapEmbedUrl::normalize(\App\Core\Input::post()->str('embed_url'))]
                );
            case 'org_structure':
                $branches = [];
                foreach (Input::post()->array('branches') as $branch) {
                    $bTitle = trim((string) ($branch['title'] ?? ''));
                    $bName = trim((string) ($branch['name'] ?? ''));
                    $bUnits = trim((string) ($branch['units'] ?? ''));
                    if ($bTitle === '' && $bName === '' && $bUnits === '') {
                        continue;
                    }
                    $branchUrl = trim((string) ($branch['url'] ?? ''));
                    if ($branchUrl !== '' && !\App\Core\UrlGuard::isSafeLink($branchUrl)) {
                        $branchUrl = '';
                    }
                    $branches[] = [
                        'title' => TextProcessor::typographPlain($bTitle, $locale),
                        'name' => trim($bName),
                        'url' => $branchUrl,
                        'units' => $bUnits,
                    ];
                }
                // Построчные поля сохраняются как есть: типографика съела бы
                // служебные маркеры разметки («- группа», «* проектный офис»).
                return array_merge(
                    BlockFieldSchema::normalize('org_structure', Input::post()->all(), $locale),
                    ['branches' => $branches]
                );
            default:
                return [];
        }
    }

    /**
     * Название ссылки документа: одна строка без разметки и не длиннее
     * кнопки — подпись в 80 знаков разорвала бы ряд файлов.
     */
    private static function linkLabel(mixed $value): string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_string($value) ? $value : '')));

        return mb_substr($label, 0, 60);
    }

    /**
     * Секторы команды нужны формам блоков «Команда» (фильтр) и «Оргструктура»
     * (готовые якори для ссылок). Для остальных типов запрос не делаем.
     *
     * @return list<array{name: string, slug: string, count: int}>
     */
    private static function departmentsFor(string $type): array
    {
        return in_array($type, ['team_list', 'org_structure'], true)
            ? \App\Models\TeamMember::departments()
            : [];
    }
}
