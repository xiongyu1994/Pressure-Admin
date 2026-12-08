<?php
/** PDF 转换队列 worker（常驻轮询，由计划任务在交互会话中启动/保活）
 *
 *  为什么不直接在 Web 进程里转：Apache(php-cgi) 会话下 WPS/Word 的 COM
 *  激活失败（0x80040154），而计划任务（仅当用户登录时运行）所在交互
 *  会话中 COM 可用 —— 已实测验证。
 *
 *  流程：常驻扫描 uploads/report/_queue/*.job（JSON: {docx, pdf, kind?}）
 *        → kind=docx（默认）：COM(KWPS/Word) 打开 docx → ExportAsFixedFormat 转 PDF
 *        → kind=xlsx：COM(KET/ET/Excel 表格) 打开 xlsx → ExportAsFixedFormat(0) 转 PDF
 *        → 成功删 job；失败写 .err 并把 job 改名为 .fail，不阻塞后续任务
 *
 *  保活：worker 常驻运行，每 30 秒刷新 _worker.lock 心跳；计划任务每分钟
 *        触发一次，flock 保证同时只有一个 worker。心跳超过 120 秒视为僵死，
 *        install_pdf_worker.ps1 会杀掉旧进程并重新拉起。
 *
 *  注意：服务器需保持桌面登录状态（计划任务"仅在用户登录时运行"）。
 */

error_reporting(E_ERROR | E_PARSE);
set_time_limit(0);
ignore_user_abort(true);

$base = dirname(__DIR__);
$queueDir = $base . '/uploads/report/_queue';
$reportDir = $base . '/uploads/report';
@mkdir($queueDir, 0777, true);

/* 单实例锁：已有一个 worker 在跑则直接退出（常驻实例会持续清空队列） */
$lockFp = fopen($queueDir . '/_worker.lock', 'c');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) exit(0);

$workerLog = $queueDir . '/_worker.log';

/** 写 worker 生命周期日志（轻量，不记录每次轮询） */
function worker_log($msg)
{
    global $workerLog;
    @file_put_contents($workerLog, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND);
}

/** 刷新心跳：report.php 据此判断 worker 是否还活着 */
function worker_heartbeat($lockFp)
{
    rewind($lockFp);
    @ftruncate($lockFp, 0);
    @fwrite($lockFp, json_encode([
        'pid' => getmypid(),
        'time' => date('Y-m-d H:i:s')
    ], JSON_UNESCAPED_UNICODE));
    @fflush($lockFp);
}

/** 清理过期临时文件：report.php 超时后不再删除 DOCX，统一由这里清理 */
function worker_cleanup($queueDir, $reportDir)
{
    $now = time();
    foreach (glob($reportDir . '/_tmp_*.docx') as $f) {
        if ($now - @filemtime($f) > 7200) @unlink($f); // 2 小时，远大于页面最长等待时间
    }
    foreach (array_merge(glob($queueDir . '/*.fail'), glob($queueDir . '/*.err')) as $f) {
        if ($now - @filemtime($f) > 86400) @unlink($f); // 失败记录保留 1 天供排查
    }
}

/** 依次尝试 ProgId 创建 COM 实例 */
function convert_com($progIds)
{
    foreach ($progIds as $progId) {
        try {
            $com = new COM($progId);
            $com->Visible = false;
            $com->DisplayAlerts = 0;
            return $com;
        } catch (Exception $e) { /* 尝试下一个 */ }
    }
    return null;
}

/** 关闭 COM 实例并置空引用 */
function close_com(&$com)
{
    if ($com) {
        try { $com->Quit(); } catch (Exception $e) { /* 忽略 */ }
        $com = null;
    }
}

/** 转换单个 docx job；返回 [ok, err]。$title 写入 PDF Title 元数据 */
function convert_one($com, $src, $dst, $title = '')
{
    $doc = null;
    try {
        $srcAbs = realpath($src);
        if (!$srcAbs) return [false, 'docx 不存在: ' . $src];
        $dst = str_replace('/', DIRECTORY_SEPARATOR, $dst);
        $doc = $com->Documents->Open($srcAbs, false, true);
        if (!$doc) return [false, 'WPS/Word 打开文档失败（返回 null）'];
        if ($title !== '') {
            try {
                // PHP COM 字符串按系统 ANSI 代码页（GBK）编组，UTF-8 须先转 GBK
                $titleGbk = iconv('UTF-8', 'GB2312', $title);
                $doc->BuiltInDocumentProperties->Item('Title')->Value = $titleGbk;
            } catch (Exception $e) { /* 标题写入失败不影响转换 */ }
        }
        try {
            $doc->ExportAsFixedFormat($dst, 17);   // wdExportFormatPDF
        } catch (Exception $e) {
            $doc->SaveAs2($dst, 17);               // 备用：wdFormatPDF
        }
        if (!is_file($dst)) return [false, '导出后 PDF 未生成'];
        return [true, ''];
    } catch (Exception $e) {
        return [false, $e->getMessage()];
    } finally {
        if ($doc) { try { $doc->Close(false); } catch (Exception $e) { /* 忽略 */ } }
    }
}

/** 转换单个 xlsx job（KET/ET/Excel 表格组件） */
function convert_xlsx_one($com, $src, $dst, $title = '')
{
    $wb = null;
    try {
        $srcAbs = realpath($src);
        if (!$srcAbs) return [false, 'xlsx 不存在: ' . $src];
        $dst = str_replace('/', DIRECTORY_SEPARATOR, $dst);
        // Workbooks.Open(FileName, UpdateLinks=0, ReadOnly=true)
        $wb = $com->Workbooks->Open($srcAbs, 0, true);
        if (!$wb) return [false, 'WPS 表格/Excel 打开文件失败（返回 null）'];
        try {
            $wb->ExportAsFixedFormat(0, $dst);     // xlTypePDF = 0
        } catch (Exception $e) {
            return [false, 'xlsx 导出 PDF 失败: ' . $e->getMessage()];
        }
        if (!is_file($dst)) return [false, '导出后 PDF 未生成'];
        return [true, ''];
    } catch (Exception $e) {
        return [false, $e->getMessage()];
    } finally {
        if ($wb) { try { $wb->Close(false); } catch (Exception $e) { /* 忽略 */ } }
    }
}

/** 标记任务失败：写原因、改名为 .fail（不再被 glob *.job 拾取）、清理源文件 */
function worker_mark_failed($jobFile, $src, $reason)
{
    @file_put_contents($jobFile . '.err', '[' . date('H:i:s') . '] ' . $reason);
    @rename($jobFile, $jobFile . '.fail');
    if ($src) @unlink($src);
}

/* 主循环：常驻运行；队列空时休眠，不退出 */
$docxCom = null;
$xlsCom = null;
$lastBeat = 0;
$lastClean = 0;
worker_log('worker 启动，pid=' . getmypid());
worker_heartbeat($lockFp);

while (true) {
    try {
        if (time() - $lastBeat >= 30) {
            worker_heartbeat($lockFp);
            $lastBeat = time();
        }
        if (time() - $lastClean >= 300) {
            worker_cleanup($queueDir, $reportDir);
            $lastClean = time();
        }

        clearstatcache();
        $jobs = glob($queueDir . '/*.job');
        if (!$jobs) {
            sleep(2);
            continue;
        }
        sort($jobs);

        foreach ($jobs as $jf) {
            if (!is_file($jf)) continue;
            $job = json_decode((string) file_get_contents($jf), true);
            if (!$job || empty($job['docx']) || empty($job['pdf'])) {
                @unlink($jf);
                continue;
            }

            $kind = ($job['kind'] ?? '') === 'xlsx' ? 'xlsx' : 'docx';
            $src = (string) $job['docx'];
            $dst = (string) $job['pdf'];
            $title = (string) ($job['title'] ?? '');
            $ok = false;
            $err = '';

            if ($kind === 'xlsx') {
                if (!$xlsCom) {
                    $xlsCom = convert_com(['KET.Application', 'ET.Application', 'Excel.Application']);
                    if (!$xlsCom) {
                        worker_mark_failed($jf, $src, '表格 COM 创建失败（KET/ET/Excel 均不可用）');
                        worker_log('表格 COM 创建失败，10 秒后重试');
                        sleep(10);
                        continue;
                    }
                }
                try {
                    list($ok, $err) = convert_xlsx_one($xlsCom, $src, $dst, $title);
                } catch (Throwable $e) {
                    $ok = false;
                    $err = $e->getMessage();
                    close_com($xlsCom); // COM 可能已失效，下次重建
                }
            } else {
                if (!$docxCom) {
                    $docxCom = convert_com(['KWPS.Application', 'Word.Application']);
                    if (!$docxCom) {
                        worker_mark_failed($jf, $src, '文字 COM 创建失败（KWPS/Word 均不可用）');
                        worker_log('文字 COM 创建失败，10 秒后重试');
                        sleep(10);
                        continue;
                    }
                }
                try {
                    list($ok, $err) = convert_one($docxCom, $src, $dst, $title);
                } catch (Throwable $e) {
                    $ok = false;
                    $err = $e->getMessage();
                    close_com($docxCom); // COM 可能已失效，下次重建
                }
            }

            if ($ok) {
                @unlink($jf);
                @unlink($src);
                worker_log('转换成功：' . basename($dst));
            } else {
                worker_mark_failed($jf, $src, $err);
                worker_log('转换失败：' . basename($dst) . ' —— ' . $err);
            }
        }
    } catch (Throwable $e) {
        worker_log('主循环异常：' . $e->getMessage());
        close_com($docxCom);
        close_com($xlsCom);
        sleep(5);
    }
}

// 理论上不会走到这里；保留兜底释放
close_com($docxCom);
close_com($xlsCom);
