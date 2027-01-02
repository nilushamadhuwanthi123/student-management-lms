<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;

class WorkflowController extends BaseController
{
    private \Workflow $workflowModel;

    public function __construct()
    {
        parent::__construct();
        $this->workflowModel = new \Workflow();
    }

    /**
     * Show pending approvals inbox for the current user.
     */
    public function index(): void
    {
        AuthMiddleware::requireAuth();
        AuthMiddleware::requireRole([
            AuthMiddleware::ROLE_SUPER_ADMIN,
            AuthMiddleware::ROLE_ADMIN,
            AuthMiddleware::ROLE_COORDINATOR,
            AuthMiddleware::ROLE_STAFF,
        ]);

        $userId = (int) session_get('user_id');
        $user = $this->getCurrentUser();

        // Super admins/admins see all pending; others see only their own
        $pendingWorkflows = [];
        try {
            if (in_array($user['role'], ['super_admin', 'admin'], true)) {
                $pendingWorkflows = $this->workflowModel->getPending();
            } else {
                $pendingWorkflows = $this->workflowModel->getByApprover($userId);
            }
        } catch (\Throwable $e) {
            error_log('Workflow index error: ' . $e->getMessage());
        }


        // A branch admin sees requests about their own branch's students.
        $scope = \App\Services\BranchScope::current();
        if (!$scope->isGlobal()) {
            // -- and any request that is waiting for them by name. When a branch
            // has no admin of its own the request goes to another one, who was
            // then never shown it, and it waited for ever.
            $pendingWorkflows = array_values(array_filter($pendingWorkflows, static fn (array $w): bool =>
                (int) ($w['current_approver_id'] ?? 0) === $userId
                || ($w['entity_type'] ?? 'student') !== 'student' || $scope->allowsStudent((int) ($w['entity_id'] ?? 0))));
        }

        foreach ($pendingWorkflows as &$w) {
            $w['can_decide'] = $this->workflowModel->mayDecide((int) ($w['current_approver_id'] ?? 0), $userId);
        }
        unset($w);

        $this->view('workflows/index', [
            'pageTitle' => 'Pending Approvals',
            'workflows' => $pendingWorkflows,
            'myId'      => $userId,
        ]);
    }

    /**
     * Approve a workflow step (POST).
     */
    public function approve(string $id): void
    {
        AuthMiddleware::requireAuth();
        // access: role-checked -- same as the Workflows inbox; ids from students and users can collide
        AuthMiddleware::requireRole([AuthMiddleware::ROLE_SUPER_ADMIN, AuthMiddleware::ROLE_ADMIN, AuthMiddleware::ROLE_COORDINATOR, AuthMiddleware::ROLE_STAFF]);
        verifyCsrfToken();

        $userId = (int) session_get('user_id');
        $reason = trim($_POST['reason'] ?? '');

        try {
            $result = $this->workflowModel->approve((int) $id, $userId, $reason);

            if ($result) {
                $this->logAudit('approve_workflow', 'workflow', (int) $id, [
                    'reason' => $reason,
                ]);
                $this->flash('success', $this->afterApproval((int) $id));
            } else {
                $this->flash('error', 'Unable to approve. You may not be the current approver for this workflow.');
            }
        } catch (\Throwable $e) {
            error_log('Workflow approve error: ' . $e->getMessage());
            $this->flash('error', 'An error occurred while processing the approval.');
        }

        $this->redirect('/workflows');
    }

    /**
     * Reject a workflow (POST).
     */
    public function reject(string $id): void
    {
        AuthMiddleware::requireAuth();
        // access: role-checked -- same as the Workflows inbox; ids from students and users can collide
        AuthMiddleware::requireRole([AuthMiddleware::ROLE_SUPER_ADMIN, AuthMiddleware::ROLE_ADMIN, AuthMiddleware::ROLE_COORDINATOR, AuthMiddleware::ROLE_STAFF]);
        verifyCsrfToken();

        $userId = (int) session_get('user_id');
        $reason = trim($_POST['reason'] ?? '');

        if ($reason === '') {
            $this->flash('error', 'A reason is required when rejecting a workflow.');
            $this->redirect('/workflows');
        }

        try {
            $result = $this->workflowModel->reject((int) $id, $userId, $reason);

            if ($result) {
                $this->logAudit('reject_workflow', 'workflow', (int) $id, [
                    'reason' => $reason,
                ]);
                $this->tellRequester((int) $id, 'Request rejected', $reason);
                $this->flash('success', 'Workflow rejected.');
            } else {
                $this->flash('error', 'Unable to reject. You may not be the current approver for this workflow.');
            }
        } catch (\Throwable $e) {
            error_log('Workflow reject error: ' . $e->getMessage());
            $this->flash('error', 'An error occurred while processing the rejection.');
        }

        $this->redirect('/workflows');
    }

    /**
     * What an approval leads to: the next person is told it is their turn,
     * or -- when that was the last signature -- the thing that was asked
     * for is done.
     *
     * That second half was missing. Every approver could agree, the request
     * was filed as completed, and the student stayed active: nothing in the
     * system ever read "completed" and acted on it.
     *
     * @return string what to tell the person who just approved
     */
    private function afterApproval(int $id): string
    {
        $wf = $this->workflowModel->find($id);
        if ($wf === null) {
            return 'Workflow step approved successfully.';
        }

        $studentId = (int) ($wf['entity_id'] ?? 0);
        $students = new \Student();
        $student = $students->find($studentId);
        $name = (string) ($student['full_name'] ?? '');

        if ($wf['status'] !== 'completed') {
            try {
                (new \Notification())->send(
                    (int) $wf['current_approver_id'],
                    'user',
                    'Waiting for your approval: ' . $name,
                    ucfirst(str_replace('_', ' ', (string) $wf['type'])) . '. Reason: ' . ($wf['reason'] ?? ''),
                    'workflow',
                    ['type' => 'workflow', 'id' => $id]
                );
            } catch (\Throwable $e) {
                error_log('Next approver was not told: ' . $e->getMessage());
            }

            return 'Approved. It now waits for the next person.';
        }

        if ($student === null) {
            return 'Workflow step approved successfully.';
        }

        if ($wf['type'] === 'deactivation') {
            $students->deactivate($studentId);
            $this->logAudit('deactivate_student', 'student', $studentId, ['reason' => $wf['reason'] ?? '', 'workflow_id' => $id]);
            $this->tellRequester($id, 'Request approved', $name);

            return t('Approved. {name} is now deactivated.', ['name' => $name]);
        }

        if ($wf['type'] === 'deletion') {
            // The record goes first into the activity log: afterwards there
            // is nothing left to look the name up in.
            $this->logAudit('delete_student', 'student', $studentId, ['name' => $name, 'reason' => $wf['reason'] ?? '', 'workflow_id' => $id]);
            $students->delete($studentId);
            $this->tellRequester($id, 'Request approved', $name);

            return t('Approved. {name} has been deleted.', ['name' => $name]);
        }

        return 'Workflow step approved successfully.';
    }

    /** Whoever asked is told how it ended. */
    private function tellRequester(int $id, string $title, string $body): void
    {
        try {
            $wf = $this->workflowModel->find($id);
            if ($wf !== null && (int) ($wf['initiated_by'] ?? 0) > 0) {
                (new \Notification())->send((int) $wf['initiated_by'], 'user', $title, $body, 'workflow', ['type' => 'workflow', 'id' => $id]);
            }
        } catch (\Throwable $e) {
            error_log('Requester was not told: ' . $e->getMessage());
        }
    }

    /**
     * Workflow history view.
     */
    public function history(): void
    {
        AuthMiddleware::requireAuth();
        // access: role-checked -- same as the Workflows inbox
        AuthMiddleware::requireRole([AuthMiddleware::ROLE_SUPER_ADMIN, AuthMiddleware::ROLE_ADMIN, AuthMiddleware::ROLE_COORDINATOR, AuthMiddleware::ROLE_STAFF]);

        $filters = [
            'type'        => trim($_GET['type'] ?? ''),
            'status'      => trim($_GET['status'] ?? ''),
            'date_from'   => trim($_GET['date_from'] ?? ''),
            'date_to'     => trim($_GET['date_to'] ?? ''),
            'entity_id'   => !empty($_GET['entity_id']) ? (int) $_GET['entity_id'] : null,
            'entity_type' => trim($_GET['entity_type'] ?? ''),
        ];

        $workflows = [];
        try {
            if (!empty($filters['entity_id']) && !empty($filters['entity_type'])) {
                $workflows = $this->workflowModel->getHistory((int) $filters['entity_id'], $filters['entity_type']);
            } else {
                $workflows = $this->workflowModel->getAllHistory(array_filter($filters));
            }
        } catch (\Throwable $e) {
            error_log('Workflow history error: ' . $e->getMessage());
        }


        // A branch admin sees requests about their own branch's students.
        $scope = \App\Services\BranchScope::current();
        if (!$scope->isGlobal()) {
            $workflows = array_values(array_filter($workflows, static fn (array $w): bool =>
                ($w['entity_type'] ?? 'student') !== 'student' || $scope->allowsStudent((int) ($w['entity_id'] ?? 0))));
        }

        $this->view('workflows/history', [
            'pageTitle'   => 'Workflow History',
            'workflows'   => $workflows,
            'history'     => $workflows,
            'filters'     => $filters,
            'currentPage' => 1,
            'totalPages'  => 1,
        ]);
    }

    /**
     * Log an audit entry.
     */
    private function logAudit(string $action, string $entityType, int $entityId, array $details = []): void
    {
        try {
            $auditLog = new \AuditLog();
            $user = $this->getCurrentUser();
            $auditLog->log(
                (int) ($user['id'] ?? 0),
                'user',
                $user['role'] ?? 'unknown',
                $action,
                $entityType,
                $entityId,
                $details
            );
        } catch (\Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }
}
