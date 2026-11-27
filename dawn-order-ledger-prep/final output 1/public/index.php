<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dawn\PayrollLeave\Database\Connection;
use Dawn\PayrollLeave\Exceptions\DuplicateRunException;
use Dawn\PayrollLeave\Exceptions\IdempotencyConflictException;
use Dawn\PayrollLeave\Exceptions\InsufficientLeaveException;
use Dawn\PayrollLeave\Exceptions\LedgerPostingException;
use Dawn\PayrollLeave\Exceptions\NotFoundException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use Dawn\PayrollLeave\Service\LeaveService;
use Dawn\PayrollLeave\Service\PayrollService;

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

try {
    $pdo = Connection::makePdo(__DIR__ . '/../.env');

    if ($method === 'GET' && $path === '/health') {
        $pdo->query('SELECT 1');
        echo json_encode(['status' => 'ok', 'db' => 'connected']);
        exit;
    }

    if ($method === 'GET' && $path === '/api/employees') {
        $rows = $pdo->query(
            'SELECT id, emp_code, role_title, department_code, monthly_base_inr, status, created_at
             FROM employees ORDER BY id ASC'
        )->fetchAll();
        echo json_encode(['employees' => $rows]);
        exit;
    }

    if ($method === 'GET' && $path === '/api/leave/balances') {
        $rows = $pdo->query(
            'SELECT e.emp_code, e.role_title, e.department_code, lt.code AS leave_type, lt.paid, lb.balance_days, lb.updated_at
             FROM leave_balances lb
             INNER JOIN employees e ON e.id = lb.employee_id
             INNER JOIN leave_types lt ON lt.id = lb.leave_type_id
             ORDER BY e.id ASC, lt.id ASC'
        )->fetchAll();
        echo json_encode(['balances' => $rows]);
        exit;
    }

    if ($method === 'GET' && preg_match('#^/api/leave/balances/([A-Za-z0-9_-]+)$#', $path, $m)) {
        $stmt = $pdo->prepare(
            'SELECT e.emp_code, lt.code AS leave_type, lt.paid, lb.balance_days, lb.updated_at
             FROM leave_balances lb
             INNER JOIN employees e ON e.id = lb.employee_id
             INNER JOIN leave_types lt ON lt.id = lb.leave_type_id
             WHERE e.emp_code = ?
             ORDER BY lt.id ASC'
        );
        $stmt->execute([$m[1]]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            http_response_code(404);
            echo json_encode(['error' => "Employee {$m[1]} not found"]);
            exit;
        }
        echo json_encode(['emp_code' => $m[1], 'balances' => $rows]);
        exit;
    }

    if ($method === 'POST' && $path === '/api/leave/deduct') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($body)) {
            throw new ValidationException('Invalid JSON request body.');
        }
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        $service = new LeaveService($pdo);
        $result = $service->deductLeaveBatch($body['items'] ?? [], $key);
        http_response_code(200);
        echo json_encode($result);
        exit;
    }

    if ($method === 'GET' && $path === '/api/payroll/runs') {
        $rows = $pdo->query(
            'SELECT id, run_code, period_month, status, total_gross_inr, total_deduction_inr, total_net_inr, created_at
             FROM payroll_runs ORDER BY id DESC'
        )->fetchAll();
        echo json_encode(['payroll_runs' => $rows]);
        exit;
    }

    if ($method === 'GET' && preg_match('#^/api/payroll/runs/([A-Za-z0-9_-]+)$#', $path, $m)) {
        $runStmt = $pdo->prepare(
            'SELECT id, run_code, period_month, status, total_gross_inr, total_deduction_inr, total_net_inr, created_at
             FROM payroll_runs WHERE run_code = ?'
        );
        $runStmt->execute([$m[1]]);
        $run = $runStmt->fetch();
        if ($run === false) {
            http_response_code(404);
            echo json_encode(['error' => "Payroll run {$m[1]} not found"]);
            exit;
        }

        $itemsStmt = $pdo->prepare(
            'SELECT e.emp_code, pri.gross_inr, pri.leave_deduction_inr, pri.net_pay_inr
             FROM payroll_run_items pri
             INNER JOIN employees e ON e.id = pri.employee_id
             WHERE pri.payroll_run_id = ?
             ORDER BY e.id ASC'
        );
        $itemsStmt->execute([(int) $run['id']]);

        $glStmt = $pdo->prepare(
            'SELECT id, journal_code, reference_code, description, status, created_at
             FROM gl_journal_entries WHERE reference_code = ?'
        );
        $glStmt->execute([$run['run_code']]);
        $journal = $glStmt->fetch() ?: null;

        $lines = [];
        if ($journal !== null) {
            $linesStmt = $pdo->prepare(
                'SELECT account_code, debit_inr, credit_inr, line_memo
                 FROM gl_journal_lines WHERE journal_entry_id = ? ORDER BY id ASC'
            );
            $linesStmt->execute([(int) $journal['id']]);
            $lines = $linesStmt->fetchAll();
        }

        echo json_encode([
            'payroll_run' => $run,
            'items' => $itemsStmt->fetchAll(),
            'gl_journal' => $journal,
            'gl_lines' => $lines,
        ]);
        exit;
    }

    if ($method === 'POST' && $path === '/api/payroll/post') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($body)) {
            throw new ValidationException('Invalid JSON request body.');
        }
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        $service = new PayrollService($pdo);
        $result = $service->postPayrollRun(
            (string) ($body['run_code'] ?? ''),
            (string) ($body['period_month'] ?? ''),
            $body['adjustments'] ?? [],
            $key,
            isset($body['journal_code']) ? (string) $body['journal_code'] : null,
        );
        http_response_code(!empty($result['replayed']) ? 200 : 201);
        echo json_encode($result);
        exit;
    }

    if ($method === 'GET' && preg_match('#^/api/gl/journals/([A-Za-z0-9_-]+)$#', $path, $m)) {
        $glStmt = $pdo->prepare(
            'SELECT id, journal_code, reference_code, description, status, created_at
             FROM gl_journal_entries WHERE journal_code = ?'
        );
        $glStmt->execute([$m[1]]);
        $journal = $glStmt->fetch();
        if ($journal === false) {
            http_response_code(404);
            echo json_encode(['error' => "GL journal {$m[1]} not found"]);
            exit;
        }
        $linesStmt = $pdo->prepare(
            'SELECT account_code, debit_inr, credit_inr, line_memo
             FROM gl_journal_lines WHERE journal_entry_id = ? ORDER BY id ASC'
        );
        $linesStmt->execute([(int) $journal['id']]);
        echo json_encode(['journal' => $journal, 'lines' => $linesStmt->fetchAll()]);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'Not found']);
} catch (ValidationException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (NotFoundException $e) {
    http_response_code(404);
    echo json_encode(['error' => $e->getMessage()]);
} catch (InsufficientLeaveException | DuplicateRunException | LedgerPostingException $e) {
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
} catch (IdempotencyConflictException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
