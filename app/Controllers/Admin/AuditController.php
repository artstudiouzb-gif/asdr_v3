<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;
use App\Models\AuditLog;
use App\Models\ErrorLog;

/**
 * Журнал действий администраторов: просмотр с фильтрами по пользователю,
 * пути, датам; пагинация. Плюс журнал ошибок сайта (вкладка «Ошибки»):
 * понятные объяснения, хранение 7 дней или ручная очистка. Только супер-админ.
 */
final class AuditController
{
    private const PER_PAGE = 50;

    public function index(): void
    {
        Auth::requireSuperAdmin();

        $method = strtoupper(Input::query()->str('method'));
        if (!in_array($method, ['AUTH', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = '';
        }
        $filters = [
            'user_id' => Input::query()->int('user_id'),
            'method' => $method,
            'q' => Input::query()->str('q', '', 200),
            'from' => Input::query()->str('from'),
            'to' => Input::query()->str('to'),
        ];
        $page = Input::query()->int('page', 1, 1);

        $result = AuditLog::search($filters, $page, self::PER_PAGE);
        $pages = max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            $page = $pages;
            $result = AuditLog::search($filters, $page, self::PER_PAGE);
        }

        View::render('admin/audit/index', [
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => $pages,
            'filters' => $filters,
            'actors' => AuditLog::actors(),
        ]);
    }

    /** Вкладка «Ошибки»: журнал ошибок сайта с фильтрами и пагинацией. */
    public function errors(): void
    {
        Auth::requireSuperAdmin();

        // Просмотр — удобный момент для авточистки просроченных записей.
        ErrorLog::purgeExpired();

        $level = strtoupper(Input::query()->str('level'));
        if (!in_array($level, ['ERROR', 'CRITICAL'], true)) {
            $level = '';
        }
        $filters = [
            'level' => $level,
            'q' => Input::query()->str('q', '', 200),
        ];
        $page = Input::query()->int('page', 1, 1);

        $result = ErrorLog::search($filters, $page, self::PER_PAGE);
        $pages = max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            $page = $pages;
            $result = ErrorLog::search($filters, $page, self::PER_PAGE);
        }

        View::render('admin/audit/errors', [
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => $pages,
            'filters' => $filters,
        ]);
    }

    /** Ручная очистка журнала ошибок. */
    public function errorsClear(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $deleted = ErrorLog::clear();
        Flash::success('Журнал ошибок очищен (удалено записей: ' . $deleted . ').');
        Redirect::to('/admin/audit/errors');
    }
}
