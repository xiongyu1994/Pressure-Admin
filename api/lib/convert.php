<?php
require_once __DIR__ . '/office_to_pdf.php';

/** docx → PDF 队列转换（共用库，被 report.php / record.php 调用）
 *
 *  为什么走 worker：Apache(php-cgi) 会话下 WPS/Word COM 激活失败（0x80040154），
 *  计划任务（交互会话）里 COM 可用 —— 已实测验证。
 *  流程：写 job 文件 → schtasks /Run 触发 worker（lib/convert_worker.php）
 *        → 轮询等待 PDF 产出（最长 40s）。
 */

if (!defined('WORKER_TASK')) {
    define('WORKER_TASK', 'InspectionPdfWorker');
}

/** php.exe 路径（worker/VBS 用）：Web 下 PHP_BINARY 通常是 php-cgi.exe，取同目录的 php.exe */
if (!defined('PHP_CLI_PATH')) {
    $cli = PHP_BINARY;
    if (stripos(basename($cli), 'php.exe') === false) {
        $alt = dirname($cli) . '/php.exe';
        if (is_file($alt)) $cli = $alt;
    }
    define('PHP_CLI_PATH', $cli);
}

/** 转换失败记录（uploads/report/_error.log，与报告/记录共用排查文件） */
function convert_log($msg)
{
    file_put_contents(dirname(__DIR__) . '/uploads/report/_error.log', '[' . date('H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

/** 确保 PDF 转换计划任务存在（首次调用时自动创建；VBS 隐藏窗口启动 worker） */
function convert_ensure_worker_task()
{
    $vbs = __DIR__ . '/convert_task.vbs';
    if (!is_file($vbs)) {
        $phpExe = str_replace('/', '\\', PHP_CLI_PATH);
        $worker = str_replace('/', '\\', __DIR__ . '/convert_worker.php');
        file_put_contents($vbs,
            'CreateObject("WScript.Shell").Run """' . $phpExe . '"" -f ""' . $worker . '""", 0, False'
        );
    }
    exec('schtasks /Query /TN "' . WORKER_TASK . '" 2>nul', $o, $rc);
    if ($rc !== 0) {
        $tr = '\\"C:\\Windows\\System32\\wscript.exe\\" \\"' . str_replace('/', '\\', $vbs) . '\\"';
        $cmd = 'schtasks /Create /TN "' . WORKER_TASK . '" /TR "' . $tr . '" /SC ONCE /ST 23:59 /F';
        exec($cmd, $o2, $rc2);
        if ($rc2 !== 0) convert_log('创建计划任务失败: rc=' . $rc2 . ' ' . implode(' ', $o2));
    }
}

/**
 * 队列转换文件 → PDF（docx 用 WPS 文字/Word，xlsx 用 WPS 表格/Excel）；
 * 成功返回 true，失败写 _error.log 并返回 false。
 * $unlinkSrc=true 时转换后删除源文件（现场生成的临时文件用）；
 * 缓存文件直接复用时务必传 false，避免缓存被删。
 */
function convert_file_via_worker($srcPath, $pdfPath, $title, $kind = 'docx', $orderCode = '', $unlinkSrc = true)
{
    // Linux 云端使用 LibreOffice headless；Windows 本地保留原有 COM worker 流程
    if (!office_to_pdf_is_windows()) {
        $ok = office_to_pdf($srcPath, $pdfPath, $title, 'convert_log');
        if ($unlinkSrc && $ok) @unlink($srcPath);
        return $ok;
    }

    // 队列目录固定为 uploads/report/_queue（convert_worker.php 只扫描这里），与源文件所在位置无关
    $queueDir = dirname(__DIR__) . '/uploads/report/_queue';
    @mkdir($queueDir, 0777, true);
    $jobFile = $queueDir . '/' . md5($orderCode . microtime()) . '.job';
    file_put_contents($jobFile, json_encode(['docx' => $srcPath, 'pdf' => $pdfPath, 'title' => $title, 'kind' => $kind]));

    convert_ensure_worker_task();
    unset($out);
    exec('schtasks /Run /TN "' . WORKER_TASK . '" 2>&1', $out, $rc);
    if ($rc !== 0) {
        // 任务实例已在运行时 /Run 会失败：worker 会循环清空队列，稍等重试一次
        sleep(2);
        unset($out);
        exec('schtasks /Run /TN "' . WORKER_TASK . '" 2>&1', $out, $rc);
    }

    $deadline = time() + 40;
    while (!is_file($pdfPath) && time() < $deadline) sleep(1);

    if (!is_file($pdfPath)) {
        $errFile = $jobFile . '.err';
        $reason = is_file($errFile) ? substr((string) file_get_contents($errFile), 0, 300) : 'worker 未在期限内产出 PDF';
        convert_log('worker 转换失败(' . $kind . '): ' . $reason . ' | schtasks rc=' . $rc);
        if ($unlinkSrc) @unlink($srcPath);
        return false;
    }

    if ($unlinkSrc) @unlink($srcPath);
    return true;
}

/** 兼容旧调用：docx → PDF 队列转换 */
function convert_docx_via_worker($docxPath, $pdfPath, $title, $orderCode, $unlinkSrc = true)
{
    return convert_file_via_worker($docxPath, $pdfPath, $title, 'docx', $orderCode, $unlinkSrc);
}
