<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Backup;
use App\Core\BackupRestore;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;

final class BackupController
{
    public function create(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        if (Input::post()->raw('backup_action') === 'restore') {
            $this->restore();
            return;
        }

        try {
            $path = Backup::create();
        } catch (\Throwable $e) {
            Flash::error('Не удалось создать бэкап: ' . $e->getMessage());
            Redirect::to('/admin/settings');
        }

        // Отдаём архив на скачивание и удаляем его с диска после отправки,
        // чтобы бэкапы не копились в storage без контроля.
        $filename = basename($path);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
        @unlink($path);
        @unlink(Backup::checksumPath($path));
        exit;
    }

    /** Скачать копию, лежащую на сервере (`storage/backups`). Файл остаётся на месте. */
    public function download(): void
    {
        Auth::requireSuperAdmin();

        $path = Backup::archivePath(Input::query()->str('file', '', 200));
        if ($path === null) {
            Flash::error('Копия не найдена: возможно, её уже удалила ротация.');
            Redirect::to('/admin/settings#backup-section');
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
    }

    private function restore(): void
    {
        if (Input::post()->raw('restore_ack') !== '1') {
            Flash::error('Подтвердите, что понимаете последствия восстановления.');
            Redirect::to('/admin/settings#backup-section');
        }

        $upload = $_FILES['backup_file'] ?? null;
        if (!is_array($upload)) {
            Flash::error('Выберите ZIP-файл резервной копии.');
            Redirect::to('/admin/settings#backup-section');
        }

        try {
            $result = BackupRestore::restoreUploaded(
                $upload,
                Input::post()->raw('restore_confirm_code')
            );
            Flash::success(sprintf(
                'Сайт восстановлен. Таблиц: %d, файлов: %d. Страховочная копия текущего состояния сохранена на сервере: %s',
                (int) $result['restored_tables'],
                (int) $result['restored_files'],
                (string) $result['safety_backup']
            ));
        } catch (\Throwable $e) {
            Flash::error($e->getMessage());
        }

        Redirect::to('/admin/settings#backup-section');
    }
}
