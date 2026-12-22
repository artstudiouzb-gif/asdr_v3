<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\BlockConversion;
use App\Core\BlockData\BlockFormData;
use App\Core\BlockData\BlockPresentationNormalizer;
use App\Core\BlockTypeRegistry;
use App\Core\BlockVersioning;
use App\Core\ConcurrencyException;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;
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
        $data = BlockFormData::collect((string) $block['type'], Input::post(), $locale);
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
