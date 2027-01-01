<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\DatabaseUpdate;
use App\Services\SystemCheck;
use App\Services\UploadKeeper;
use Throwable;

/** Settings > System check: is this server ready for the code that is on it? */
class SystemController extends BaseController
{
    public function index(): void
    {
        AuthMiddleware::requireSuperAdmin();

        $keeper = new UploadKeeper();
        $this->view('settings/system', [
            'pageTitle'     => 'System check',
            'activePage'    => 'settings',
            'activeSubPage' => 'system',
            'plan'          => array_keys((new DatabaseUpdate($this->db))->plan(), 'run', true),
            'missing'       => (new SystemCheck($this->db))->missingFiles(),
            'uploadLimit'   => upload_size_limit(),
            'copyWorks'     => $keeper->works(),
            'jobRuns'       => (new \App\Services\TimedJobs($this->db))->lastRuns(),
        ]);
    }

    public function updateDatabase(): void
    {
        AuthMiddleware::requireSuperAdmin();
        verifyCsrfToken();
        @set_time_limit(300);

        try {
            $r = (new DatabaseUpdate($this->db))->apply();
        } catch (Throwable $e) {
            $r = ['done' => [], 'failed' => '-', 'error' => $e->getMessage()];
        }
        $this->audit($r);

        if ($r['failed'] !== null) {
            error_log('Database update stopped at ' . $r['failed'] . ': ' . $r['error']);
            $this->flash('error', t('The update stopped at {file}. Nothing that was there has been lost. Send this to whoever looks after the server: {error}', [
                'file' => $r['failed'], 'error' => mb_substr((string) $r['error'], 0, 300),
            ]));
        } else {
            $this->flash('success', t('The database is up to date. {n} changes were made.', ['n' => count($r['done'])]));
        }
        $this->redirect('/settings/system');
    }

    private function audit(array $r): void
    {
        try {
            (new \AuditLog())->log((int) session_get('user_id'), 'user', (string) session_get('user_role'), 'update_database', 'system', 0, [
                'done' => $r['done'], 'failed' => $r['failed'],
            ]);
        } catch (Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }
}
