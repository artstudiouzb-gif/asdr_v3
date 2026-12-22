<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\FormNotifier;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\Session;
use App\Core\SocialPublisher;
use App\Core\SocialSettings;
use App\Core\TelegramBot;
use App\Core\TelegramGateway;
use App\Core\TelegramLink;
use App\Core\View;
use App\Models\Setting;
use App\Models\User;

/**
 * Единый раздел «Telegram»: бот, привязка администратора, публикация в канал и
 * уведомления о заявках. Раньше эти настройки лежали в трёх местах
 * («Настройки», «Профиль», «Соцсети»), и было неочевидно, что токен бота для
 * входа и токен публикации — разные поля.
 *
 * Порядок на странице повторяет порядок подключения: токен → привязка →
 * канал → уведомления.
 */
final class TelegramController
{
    private const DETECTED_CHANNELS_SESSION_KEY = 'telegram_detected_channels';

    public function index(): void
    {
        Auth::requireSuperAdmin();

        // Результат определения нужен только для следующего показа формы:
        // ID подставляется в поле, но не сохраняется без явного подтверждения.
        Session::start();
        $detectedChannels = $_SESSION[self::DETECTED_CHANNELS_SESSION_KEY] ?? [];
        unset($_SESSION[self::DETECTED_CHANNELS_SESSION_KEY]);
        if (!is_array($detectedChannels)) {
            $detectedChannels = [];
        }

        $botConfigured = trim((string) Setting::get('telegram_bot_token', '')) !== '';
        $botUsername = trim((string) Setting::get('telegram_bot_username', ''));
        $botVerifiedAt = trim((string) Setting::get('telegram_bot_verified_at', ''));
        $user = User::findById((int) Auth::id());

        View::render('admin/telegram/index', [
            'botConfigured' => $botConfigured,
            'botUsername' => $botUsername,
            'botVerifiedAt' => $botVerifiedAt,
            // Страница не должна зависать до 10 секунд при каждом открытии:
            // внешний API вызывается только явной кнопкой «Проверить».
            'botOk' => $botConfigured && $botVerifiedAt !== '',
            'linked' => (int) ($user['telegram_chat_id'] ?? 0) > 0,
            'myChatId' => (int) ($user['telegram_chat_id'] ?? 0),
            // Код показываем только пока не привязан — иначе он лишний шум.
            'linkCode' => ($botConfigured && (int) ($user['telegram_chat_id'] ?? 0) === 0)
                ? TelegramLink::code()
                : null,
            'channel' => SocialSettings::configFor('telegram'),
            'detectedChannels' => $detectedChannels,
            'channelOwnTokenConfigured' => trim((string) Setting::get('social_telegram_token', '')) !== '',
            'channelEnabled' => SocialSettings::isEnabled('telegram'),
            'notifyChatIds' => (string) Setting::get('telegram_notify_chat_ids', ''),
            'gatewayConfigured' => TelegramGateway::isConfigured(),
            'setupRestricted' => Auth::requiresTwoFactorSetup(),
        ]);
    }

    /** Шаг 1: токен бота. */
    public function saveBot(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $token = Input::post()->str('telegram_bot_token');
        $current = trim((string) Setting::get('telegram_bot_token', ''));
        $clear = Input::post()->bool('clear_telegram_bot_token');

        // Ограниченная onboarding-сессия может впервые настроить бота, но не
        // может заменить уже работающий канал доставки кодов.
        if (Auth::requiresTwoFactorSetup() && $current !== ''
            && ($clear || ($token !== '' && !hash_equals($current, $token)))) {
            http_response_code(403);
            View::render('errors/403');
            return;
        }

        if ($clear) {
            if (!hash_equals('REMOVE', strtoupper(Input::post()->str('confirm_clear_bot')))) {
                Flash::error('Токен не удалён: введите REMOVE в поле подтверждения.');
                Redirect::to('/admin/telegram#telegram-bot');
            }
            Setting::set('telegram_bot_token', '');
            Setting::set('telegram_bot_username', '');
            Setting::set('telegram_bot_verified_at', '');
        } elseif ($token !== '') {
            if (!self::looksLikeToken($token)) {
                Flash::error(
                    'Токен не сохранён: ожидается вид 1234567890:AA… '
                    . 'Без слова «bot» в начале, пробелов и имени бота.'
                );
                Redirect::to('/admin/telegram#telegram-bot');
            }
            Setting::set('telegram_bot_token', $token);
            Setting::set('telegram_bot_username', '');
            Setting::set('telegram_bot_verified_at', '');
        }

        Flash::success($token === '' && !$clear
            ? 'Сохранённый токен не изменён.'
            : ($clear ? 'Токен бота удалён.' : 'Токен сохранён. Теперь нажмите «Проверить бота».'));

        Redirect::to('/admin/telegram#telegram-bot');
    }

    /** Шаг 1: проверка токена через getMe. */
    public function checkBot(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $candidate = Input::post()->str('telegram_bot_token');
        if ($candidate !== '' && !self::looksLikeToken($candidate)) {
            Flash::error('Токен выглядит неверно и не отправлен на проверку.');
            Redirect::to('/admin/telegram#telegram-bot');
        }

        $checkingStored = $candidate === '';
        $me = $checkingStored ? TelegramBot::getMe() : TelegramBot::getMeWithToken($candidate);
        if (is_array($me)) {
            $username = (string) ($me['username'] ?? '');
            if ($checkingStored) {
                Setting::set('telegram_bot_username', $username);
                Setting::set('telegram_bot_verified_at', date('Y-m-d H:i:s'));
            }
            Flash::success('Бот отвечает: @' . $username . '.'
                . ($checkingStored ? '' : ' Проверенный токен ещё не сохранён.'));
        } else {
            if ($checkingStored) {
                Setting::set('telegram_bot_username', '');
                Setting::set('telegram_bot_verified_at', '');
            }
            Flash::error(
                'Бот не отвечает. Telegram отклоняет токен («Not Found» приходит именно на неверный токен). '
                . 'Возьмите токен у @BotFather: /mybots → ваш бот → API Token.'
            );
        }

        Redirect::to('/admin/telegram#telegram-bot');
    }

    /**
     * Определение id канала. У закрытого канала нет имени `@name`, и числовой
     * `-100…` иначе добывают через сторонние боты. Бот видит свои каналы в
     * getUpdates, как только его сделали администратором.
     */
    public function detectChannel(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        if (!TelegramBot::isConfigured()) {
            Flash::error('Сначала сохраните токен бота.');
            Redirect::to('/admin/telegram#telegram-channel');
        }

        $channels = TelegramBot::channelsFromUpdates();
        if ($channels === null) {
            Flash::error(
                'Telegram не ответил на запрос обновлений. Проверьте токен кнопкой «Проверить бота»; '
                . 'если у бота настроен webhook, getUpdates не работает, пока он включён. '
                . 'Подробности — в журнале ошибок.'
            );
            Redirect::to('/admin/telegram#telegram-channel');
        }
        if ($channels === []) {
            Flash::error(
                'Каналы не найдены. Добавьте бота администратором в канал и отправьте туда любое сообщение, '
                . 'затем нажмите «Определить ID» ещё раз. Telegram отдаёт боту события только после этого.'
            );
            Redirect::to('/admin/telegram#telegram-channel');
        }

        Session::start();
        $_SESSION[self::DETECTED_CHANNELS_SESSION_KEY] = $channels;

        if (count($channels) === 1) {
            $chat = $channels[0];
            Flash::success(
                'Найден канал «' . $chat['title'] . '» — ID ' . $chat['id']
                . ' автоматически вставлен в поле «Канал». Проверьте и нажмите «Сохранить канал».'
            );
        } else {
            foreach ($channels as $chat) {
                Flash::success('Найден канал «' . $chat['title'] . '» — ID: ' . $chat['id']);
            }
            Flash::success('Найдено несколько каналов. Выберите нужный под полем «Канал».');
        }
        Redirect::to('/admin/telegram#telegram-channel');
    }

    /**
     * Отправить итоги недели прямо сейчас. Кнопка, а не только расписание:
     * редактор сам выбирает момент — например, дописав коллаж на обложку.
     */
    public function sendRoundup(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        // Кнопку нажал человек — отправляем и повторно, и при выключенном
        // расписании: это осознанное действие.
        $res = \App\Core\WeeklyRoundup::send(null, null, true);

        if ($res['sent']) {
            Flash::success('Итоги недели отправлены в канал: материалов в сводке — ' . $res['items'] . '.');
        } else {
            Flash::error('Сводка не отправлена. ' . $res['reason']);
        }

        Redirect::to('/admin/telegram#telegram-extras');
    }

    /** Шаг 2: подтверждение привязки своего аккаунта. */
    public function link(): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $res = TelegramLink::confirm((int) Auth::id(), \App\Core\Input::post()->str('password', '', 4096));
        if ($res['ok']) {
            Flash::success($res['message']);
        } else {
            Flash::error($res['message']);
        }

        Redirect::to('/admin/telegram');
    }

    /** Шаг 3: канал для публикации новостей. */
    public function saveChannel(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();
        self::requireCompletedTwoFactorSetup();

        $chatId = SocialSettings::normalizeTelegramChatId(Input::post()->raw('chat_id'));
        $signature = Input::post()->str('signature');
        $ownToken = Input::post()->str('own_token');
        if ($chatId === null) {
            Flash::error('Канал указан неверно: используйте @имя_канала или ID вида -1001234567890.');
            Redirect::to('/admin/telegram#telegram-channel');
        }
        $signatureError = SocialSettings::telegramSignatureError($signature);
        if ($signatureError !== null) {
            Flash::error($signatureError);
            Redirect::to('/admin/telegram#telegram-channel');
        }
        if ($ownToken !== '' && !self::looksLikeToken($ownToken)) {
            Flash::error('Отдельный токен публикации не сохранён: ожидается вид 1234567890:AA…');
            Redirect::to('/admin/telegram#telegram-channel');
        }
        $enabled = Input::post()->bool('enabled') ? '1' : '0';

        Setting::set('social_telegram_chat_id', $chatId);
        Setting::set('social_telegram_signature', $signature);
        Setting::set('social_telegram_enabled', $enabled);
        Setting::set('social_telegram_format', (string) SocialSettings::normalizeConfigField('telegram', 'format', Input::post()->raw('format', 'auto')));
        Setting::set('social_telegram_silent', Input::post()->bool('silent') ? '1' : '0');
        Setting::set('social_telegram_second_lang', (string) SocialSettings::normalizeConfigField('telegram', 'second_lang', Input::post()->raw('second_lang', 'inline')));
        Setting::set('social_telegram_buttons', Input::post()->bool('buttons') ? '1' : '0');
        if (Input::post()->bool('clear_own_token')) {
            Setting::set('social_telegram_token', '');
        } elseif ($ownToken !== '') {
            Setting::set('social_telegram_token', $ownToken);
        }

        if ($chatId !== '') {
            if ($enabled === '1') {
                Flash::success('Канал «' . $chatId . '» сохранён, авто-публикация включена.');
            } else {
                Flash::success('Канал «' . $chatId . '» сохранён (авто-публикация отключена).');
            }
        } else {
            Flash::success('Настройки канала сохранены.');
        }

        Redirect::to('/admin/telegram#telegram-channel');
    }

    /** Шаг 3: проверка канала и прав бота в нём. */
    public function checkChannel(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();
        self::requireCompletedTwoFactorSetup();

        $cfg = SocialSettings::configFor('telegram');
        $submittedChatId = SocialSettings::normalizeTelegramChatId(Input::post()->raw('chat_id', (string) ($cfg['chat_id'] ?? '')));
        if ($submittedChatId === null) {
            Flash::error('Канал указан неверно: используйте @имя_канала или ID вида -1001234567890.');
            Redirect::to('/admin/telegram#telegram-channel');
        }
        $cfg['chat_id'] = $submittedChatId;
        $ownToken = Input::post()->str('own_token');
        if ($ownToken !== '') {
            if (!self::looksLikeToken($ownToken)) {
                Flash::error('Отдельный токен публикации выглядит неверно.');
                Redirect::to('/admin/telegram#telegram-channel');
            }
            $cfg['token'] = $ownToken;
        } elseif (Input::post()->bool('clear_own_token')) {
            $cfg['token'] = trim((string) Setting::get('telegram_bot_token', ''));
        }

        $result = (new SocialPublisher())->checkTelegram($cfg);
        foreach ($result['steps'] as $step) {
            $line = $step['name'] . ': ' . $step['text'];
            if ($step['ok']) {
                Flash::success($line);
            } else {
                Flash::error($line);
            }
        }
        if ($result['ok']) {
            Flash::success('Публикация настроена верно.');
        }

        Redirect::to('/admin/telegram#telegram-channel');
    }

    /** Шаг 4: получатели уведомлений о заявках форм и резервный Gateway. */
    public function saveExtras(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();
        self::requireCompletedTwoFactorSetup();

        $rawChatIds = Input::post()->str('telegram_notify_chat_ids');
        if (mb_strlen($rawChatIds) > 5000) {
            Flash::error('Список получателей слишком длинный.');
            Redirect::to('/admin/telegram#telegram-extras');
        }
        $chatIds = FormNotifier::parseChatIds($rawChatIds);
        if ($rawChatIds !== '' && $chatIds === []) {
            Flash::error('Не найдено ни одного корректного chat_id получателя.');
            Redirect::to('/admin/telegram#telegram-extras');
        }
        Setting::set('telegram_notify_chat_ids', implode(', ', $chatIds));
        Setting::set(\App\Core\LoginAlert::SUCCESS_KEY, Input::post()->bool('telegram_login_alert_success') ? '1' : '0');
        Setting::set(\App\Core\LoginAlert::FAILURE_KEY, Input::post()->bool('telegram_login_alert_failure') ? '1' : '0');
        Setting::set(
            \App\Core\WeeklyRoundup::ENABLED_KEY,
            Input::post()->bool('telegram_roundup') ? '1' : '0'
        );
        // Обложка сводки: загрузка файла или адрес из медиабиблиотеки.
        // Пустое присланное поле — явная очистка (кнопка «×»).
        $cover = \App\Core\ImageField::resolve(
            'telegram_roundup_image_file',
            'telegram_roundup_image',
            (string) Setting::get(\App\Core\WeeklyRoundup::COVER_KEY, ''),
            (int) Auth::id()
        );
        if ($cover !== null) {
            Setting::set(\App\Core\WeeklyRoundup::COVER_KEY, $cover);
        }
        $gatewayToken = Input::post()->str('telegram_gateway_token', '', 10000);
        if (Input::post()->bool('clear_telegram_gateway_token')) {
            Setting::set('telegram_gateway_token', '');
        } elseif ($gatewayToken !== '') {
            Setting::set('telegram_gateway_token', $gatewayToken);
        }

        Flash::success('Дополнительные настройки сохранены.');
        Redirect::to('/admin/telegram#telegram-extras');
    }

    /** Проверка доставки уведомлений без сохранения введённого списка. */
    public function checkExtras(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();
        self::requireCompletedTwoFactorSetup();

        if (!TelegramBot::isConfigured()) {
            Flash::error('Сначала настройте и проверьте основного Telegram-бота.');
            Redirect::to('/admin/telegram#telegram-extras');
        }
        $raw = Input::post()->str('telegram_notify_chat_ids');
        if (mb_strlen($raw) > 5000) {
            Flash::error('Список получателей слишком длинный.');
            Redirect::to('/admin/telegram#telegram-extras');
        }
        $ids = FormNotifier::parseChatIds($raw);
        if ($ids === []) {
            Flash::error('Укажите хотя бы один корректный chat_id получателя.');
            Redirect::to('/admin/telegram#telegram-extras');
        }

        $sent = 0;
        foreach ($ids as $chatId) {
            if (TelegramBot::sendMessage(
                $chatId,
                '<b>Проверка уведомлений ASDR CMS</b>' . "\n\n"
                . 'Соединение с Telegram работает. Этот chat_id готов получать заявки с сайта.'
            )) {
                $sent++;
            }
        }
        if ($sent === count($ids)) {
            Flash::success('Тестовое уведомление доставлено всем получателям: ' . $sent . '.');
        } else {
            Flash::error('Доставлено ' . $sent . ' из ' . count($ids)
                . '. Проверьте chat_id и убедитесь, что получатель запустил бота.');
        }

        Redirect::to('/admin/telegram#telegram-extras');
    }

    /** Токен Bot API: цифры, двоеточие, ключ. */
    private static function looksLikeToken(string $token): bool
    {
        return strlen($token) <= 256
            && (bool) preg_match('/^\d{6,}:[A-Za-z0-9_-]{30,}$/', $token);
    }

    private static function requireCompletedTwoFactorSetup(): void
    {
        if (Auth::requiresTwoFactorSetup()) {
            http_response_code(403);
            View::render('errors/403');
            exit;
        }
    }
}
