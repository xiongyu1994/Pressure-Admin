<?php
/** 呼吸阀调校报告 docx 生成库（独立字段，不与安全阀校验报告/记录共用）
 *
 *  模板：uploads/tpl/s{siteId}/...（由 tpl 表 type='呼吸阀报告' 的 filePath 指向），
 *        模板内 23 处占位符统一为 ${breath_xxx}，字段清单见 breath_valve_fields()。
 *  后续新 C 端上传呼吸阀报告字段时：字段名用 breath_xxx（与占位符一致），
 *  调用 build_breath_valve_docx($data, $siteId) 生成 docx。
 *  复用 docx_tpl.php 的 normalize_placeholders / apply_placeholders（与校验记录同机制）。
 */

require_once __DIR__ . '/docx_tpl.php';

/**
 * 呼吸阀报告独立字段清单：占位符名 => [中文名, 输入提示]
 * 注意：字段名全部带 breath_ 前缀，与校验报告/记录（cust_name、manu_no 等）完全隔离，
 *       后续新 C 端按此清单上传字段即可，不会污染现有安全阀业务。
 */
function breath_valve_fields()
{
    return [
        'breath_report_no'          => ['报告编号', 'WHYH-LX- 后的编号，如 2026001'],
        'breath_cust_name'          => ['使用单位', '填写完整单位名称（含有限公司等后缀）'],
        'breath_address'            => ['单位地址', ''],
        'breath_contact'            => ['联系人', ''],
        'breath_tel'                => ['联系电话', ''],
        'breath_manufacturer'       => ['制造单位', '填写完整制造单位名称（含后缀）'],
        'breath_valve_model'        => ['阀门型号', ''],
        'breath_dn'                 => ['公称通径', '数字，模板已带 mm 单位'],
        'breath_serial_no'          => ['产品编号（序列号）', ''],
        'breath_location'           => ['安装位置', ''],
        'breath_req_out_press'      => ['要求呼出压力', '数字，模板已带 KPa 单位'],
        'breath_req_in_press'       => ['要求吸入压力', '数字，模板已带 KPa 单位'],
        'breath_valve_type'         => ['阀门型式', ''],
        'breath_out_press'          => ['呼出压力', '数字，模板已带 KPa 单位'],
        'breath_out_leak'           => ['呼出泄漏量', '数字，模板已带 m³/h 单位'],
        'breath_out_leak_test_press'=> ['呼出泄漏量测试压力', '数字，模板已带 KPa 单位'],
        'breath_in_press'           => ['吸入压力', '数字，模板已带 KPa 单位'],
        'breath_in_leak'            => ['吸入泄漏量', '数字，模板已带 m³/h 单位'],
        'breath_in_leak_test_press' => ['吸入泄漏量测试压力', '数字，模板已带 KPa 单位'],
        'breath_calib_date'         => ['调校日期', '提交时自动生成（当天日期），无需填写'],
        'breath_next_calib_date'    => ['下次调校日期', '提交时自动生成（+1年减1天），无需填写'],
        'breath_inspector_date'     => ['校验人员日期', '提交时自动生成（提交当天），无需填写'],
        'breath_approver_date'      => ['审批人员日期', '提交时自动生成（提交当天），无需填写'],
    ];
}

/** HMI 上传时附带的判定字段（不占 23 个模板字段，仅用于替换模板里写死的“合格”） */
function breath_valve_verdict_keys()
{
    return [
        'breath_out_press_pass',
        'breath_out_leak_pass',
        'breath_in_press_pass',
        'breath_in_leak_pass',
        'breath_conclusion',
    ];
}

/** 中文日期归一化：2026-12-14 / 2026/12/14 → 2026年12月14日；已是中文格式原样返回 */
function breath_valve_date($v)
{
    $v = trim((string) $v);
    if ($v === '') return '';
    if (preg_match('/^(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})/', $v, $m)) {
        return $m[1] . '年' . intval($m[2]) . '月' . intval($m[3]) . '日';
    }
    return $v;
}

/**
 * 呼吸阀报告签名：按报告所属站点取「校验/检验人员」「审核人员」的手写签名。
 * 与校验报告不同，这里绝不跨站点取签名；站点2报告只会嵌站点2账号的签名。
 * kind: inspector=校验人员，approver=审核人员；无签名返回 ''。
 */
function breath_valve_site_sign_path($siteId, $kind)
{
    $siteId = (int) $siteId;
    if ($siteId <= 0) return '';

    try {
        if ($kind === 'inspector') {
            $rows = q_all(
                "SELECT sign FROM sys_user
                  WHERE site_id = ? AND is_del = 0 AND status = 1 AND sign <> ''
                    AND identity IN ('检验人员','检验员','校验人员','校验员')
                  ORDER BY FIELD(identity,'校验员','检验员','检验人员','校验人员') DESC, id DESC
                  LIMIT 5",
                [$siteId]
            );
        } elseif ($kind === 'approver') {
            $rows = q_all(
                "SELECT sign FROM sys_user
                  WHERE site_id = ? AND is_del = 0 AND status = 1 AND sign <> ''
                    AND identity IN ('审核员','审核人员','录入审核')
                  ORDER BY FIELD(identity,'录入审核','审核人员','审核员') DESC, id DESC
                  LIMIT 5",
                [$siteId]
            );
        } else {
            return '';
        }
    } catch (Throwable $e) {
        return '';
    }

    foreach ($rows as $u) {
        $sign = trim((string) ($u['sign'] ?? ''));
        if ($sign === '') continue;
        $p = dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $sign), '/');
        if (is_file($p)) return $p;
    }
    return '';
}

/** 读取签名 PNG，并复用校验记录的裁白逻辑，保证签名在报告框内清晰显示 */
function breath_valve_sign_binary($path)
{
    if ($path === '' || !is_file($path)) return '';
    $bin = (string) @file_get_contents($path);
    if ($bin === '') return '';
    if (function_exists('signature_fit_png')) $bin = signature_fit_png($bin);
    return $bin;
}

/** 生成一段内嵌签名图片的 DrawingML（24mm × 12mm，与校验报告签名框比例一致） */
function breath_valve_sign_drawing_xml($rid, $docPrId, $descr, $wMm = 24, $hMm = 12)
{
    $cx = (int) round($wMm * 36000);
    $cy = (int) round($hMm * 36000);
    $rid = htmlspecialchars((string) $rid, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $descr = htmlspecialchars((string) $descr, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $docPrId = (int) $docPrId;

    return '<w:r><w:drawing>'
        . '<wp:inline distT="0" distB="0" distL="0" distR="0"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
        . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
        . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
        . '<wp:docPr id="' . $docPrId . '" name="' . $descr . '" descr="' . $descr . '"/>'
        . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
        . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
        . '<pic:pic><pic:nvPicPr><pic:cNvPr id="' . $docPrId . '" name="' . $descr . '"/><pic:cNvPicPr/></pic:nvPicPr>'
        . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
        . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
        . '</pic:pic></a:graphicData></a:graphic>'
        . '</wp:inline></w:drawing></w:r>';
}

/** 在「校验人员：」「审批人员：」所在段落尾部插入签名图片 */
function breath_valve_place_sign_drawing(&$xml, $label, $drawingXml)
{
    $pattern = '/(<w:p\b[^>]*>(?:(?!<\/w:p>).)*?<w:t[^>]*>' . preg_quote($label, '/')
        . '<\/w:t>(?:(?!<\/w:p>).)*?)(<\/w:p>)/s';
    $count = 0;
    $xml = preg_replace_callback($pattern, function ($m) use ($drawingXml) {
        return $m[1] . $drawingXml . $m[2];
    }, $xml, 1, $count);
    return $count === 1;
}

/**
 * 把站点签名写入 docx：新增 media + rels，并在两个签名栏插入图片。
 * 模板本身不需要改动；站点没有对应签名时该栏保持空白。
 */
function breath_valve_embed_signatures($zip, &$xml, $siteId)
{
    $rels = $zip->getFromName('word/_rels/document.xml.rels');
    if (!$rels) return false;

    preg_match_all('/Id="rId(\d+)"/', $rels, $ridMatches);
    $nextRid = $ridMatches[1] ? (int) max(array_map('intval', $ridMatches[1])) + 1 : 1;
    preg_match_all('/<wp:docPr\b[^>]*\bid="(\d+)"/', $xml, $docMatches);
    $nextDocPr = $docMatches[1] ? (int) max(array_map('intval', $docMatches[1])) + 1 : 1;

    $specs = [
        ['inspector', '校验人员：', 'breath_inspector_sign'],
        ['approver',  '审批人员：', 'breath_approver_sign'],
    ];
    $newRels = '';
    $inserted = 0;

    foreach ($specs as $spec) {
        list($kind, $label, $descr) = $spec;
        $path = breath_valve_site_sign_path($siteId, $kind);
        $bin = breath_valve_sign_binary($path);
        if ($bin === '') continue;

        $rid = 'rId' . $nextRid++;
        $mediaName = 'word/media/' . $descr . '.png';
        $zip->deleteName($mediaName);
        $zip->addFromString($mediaName, $bin);
        $newRels .= '<Relationship Id="' . $rid . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            . ' Target="media/' . $descr . '.png"/>';

        if (breath_valve_place_sign_drawing($xml, $label, breath_valve_sign_drawing_xml($rid, $nextDocPr++, $descr))) {
            $inserted++;
        }
    }

    if ($inserted === 0) return false;

    $relPath = 'word/_rels/document.xml.rels';
    $rels = str_replace('</Relationships>', $newRels . '</Relationships>', $rels);
    $zip->deleteName($relPath);
    $zip->addFromString($relPath, $rels);
    return true;
}

/**
 * 字段映射：C 端数据（键名 breath_xxx）→ 占位符值
 * 未传字段留空；日期字段自动归一化；其它字段按字符串透传。
 */
function build_breath_valve_field_map($data)
{
    $data = is_array($data) ? $data : [];
    $dateFields = [
        'breath_calib_date' => 1, 'breath_next_calib_date' => 1,
        'breath_inspector_date' => 1, 'breath_approver_date' => 1,
    ];
    $fields = [];
    foreach (array_keys(breath_valve_fields()) as $key) {
        $v = array_key_exists($key, $data) && $data[$key] !== null ? (string) $data[$key] : '';
        if (isset($dateFields[$key])) $v = breath_valve_date($v);
        $fields[$key] = $v;
    }
    return $fields;
}

/**
 * 呼吸阀模板路径：优先取站点目录，回退到通用 uploads/tpl/tpl_breath_valve.docx
 * 站点模板由 tpl 表 filePath 指定（上传时按 s{siteId} 分目录）。
 */
function breath_valve_tpl_path($siteId = 0)
{
    $root = dirname(__DIR__) . '/uploads';
    $tplRoot = $root . '/tpl';
    $siteId = (int) $siteId;

    // 1) 指定站点目录下按 breath 关键字找模板文件
    if ($siteId > 0) {
        $dir = $tplRoot . '/s' . $siteId;
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.docx') as $f) {
                if (stripos(basename($f), 'breath') !== false && is_file($f)) return $f;
            }
        }
    }

    // 2) 查 tpl 表 type='呼吸阀报告' 的 file_path，优先本站点、再回退其它站点（字段结构一致）
    if (function_exists('q_all')) {
        try {
            $rows = q_all(
                "SELECT site_id, file_path FROM tpl WHERE type='呼吸阀报告' AND is_del=0 AND file_path<>'' ORDER BY (site_id = ?) DESC, id DESC",
                [$siteId]
            );
            foreach ($rows as $r) {
                $p = $root . '/' . ltrim((string) $r['file_path'], '/');
                if (is_file($p)) return $p;
            }
        } catch (Throwable $e) { /* 表不存在时走后续兜底 */ }
    }

    // 3) 扫描所有站点目录兜底
    foreach (glob($tplRoot . '/s*', GLOB_ONLYDIR) as $d) {
        foreach (glob($d . '/*.docx') as $f) {
            if (stripos(basename($f), 'breath') !== false && is_file($f)) return $f;
        }
    }
    $common = $tplRoot . '/tpl_breath_valve.docx';
    return is_file($common) ? $common : '';
}

/** 判定值 → 合格/不合格；空值按合格，兼容后台 Demo 手工表单 */
function breath_valve_verdict_text($v)
{
    $s = strtolower(trim((string) $v));
    if (in_array($s, ['0', 'false', 'no', 'n', 'fail', '不合格'], true)) return '不合格';
    return '合格';
}

/**
 * 模板里四项判定和“校验结论”原本写死为“合格”，这里按 HMI 上传的判定替换。
 * 校验结论口径：四项中只要有一项不合格，结论就是不合格。
 */
function breath_valve_apply_verdicts(&$xml, $fields)
{
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml)) return;
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    $get = function ($k) use ($fields) {
        return isset($fields[$k]) ? $fields[$k] : '';
    };
    $outPress = breath_valve_verdict_text($get('breath_out_press_pass'));
    $outLeak  = breath_valve_verdict_text($get('breath_out_leak_pass'));
    $inPress  = breath_valve_verdict_text($get('breath_in_press_pass'));
    $inLeak   = breath_valve_verdict_text($get('breath_in_leak_pass'));

    // 只要有一项不合格，结论强制不合格（即使前端传了错误的结论）
    $anyFail = in_array('不合格', [$outPress, $outLeak, $inPress, $inLeak], true);
    $conclusion = $anyFail ? '不合格' : breath_valve_verdict_text($get('breath_conclusion'));

    $replaceCell = function ($cell, $newText) use ($xp) {
        if (!$cell) return;
        $nodes = $xp->query('.//w:t', $cell);
        if (!$nodes) return;
        foreach ($nodes as $node) {
            $old = trim((string) $node->nodeValue);
            if ($old === '合格' || $old === '不合格') $node->nodeValue = $newText;
        }
    };

    $rows = $xp->query('//w:tr');
    if (!$rows) return;
    // 模板中判定行的首格因纵向合并为空，需记住上一行的字段名来区分四判定格
    $prevLabel = '';
    foreach ($rows as $tr) {
        $cells = $xp->query('./w:tc', $tr);
        if (!$cells || $cells->length < 2) continue;
        $texts = [];
        foreach ($cells as $cell) $texts[] = trim((string) $cell->textContent);
        $first = $texts[0];

        if (strpos($first, '校验结论') !== false) {
            foreach ($cells as $cell) $replaceCell($cell, $conclusion);
            $prevLabel = $first;
            continue;
        }

        $found = [];
        foreach ($texts as $idx => $text) {
            if ($text === '合格' || $text === '不合格') $found[] = $idx;
        }
        if ($found) {
            if (strpos($prevLabel, '呼出压力') !== false) {
                $replaceCell($cells->item($found[0]), $outPress);
                if (count($found) > 1) $replaceCell($cells->item(end($found)), $outLeak);
            } elseif (strpos($prevLabel, '吸入压力') !== false) {
                $replaceCell($cells->item($found[0]), $inPress);
                if (count($found) > 1) $replaceCell($cells->item(end($found)), $inLeak);
            }
        }
        if ($first !== '') $prevLabel = $first;
    }
    $xml = $dom->saveXML();
}

/**
 * 生成呼吸阀调校报告 docx（返回临时文件绝对路径；失败返回 ''，不抛异常）
 * 复用校验报告/记录的占位符替换机制，但字段完全独立。
 */
function build_breath_valve_docx($data, $siteId = 0)
{
    $tpl = breath_valve_tpl_path($siteId);
    if ($tpl === '' || !is_file($tpl)) return '';

    $fields = build_breath_valve_field_map($data);
    // 判定字段不占 23 个模板占位符，仅用于替换表格里写死的“合格”
    foreach (breath_valve_verdict_keys() as $vk) {
        $fields[$vk] = isset($data[$vk]) ? (string) $data[$vk] : '';
    }

    $tmpDir = dirname(__DIR__) . '/uploads/report';
    @mkdir($tmpDir, 0777, true);
    $tmp = $tmpDir . '/_tmp_breath_' . md5(uniqid('', true)) . '.docx';
    if (!copy($tpl, $tmp)) return '';

    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) { @unlink($tmp); return ''; }
    $xml = $zip->getFromName('word/document.xml');
    if (!$xml) { $zip->close(); @unlink($tmp); return ''; }

    $resolve = function ($name) use ($fields) {
        return array_key_exists($name, $fields) ? $fields[$name] : null;
    };
    $newXml = apply_placeholders(normalize_placeholders($xml), $resolve);

    // 按 HMI 判定替换模板里写死的“合格”（任一项不合格 → 校验结论不合格）
    breath_valve_apply_verdicts($newXml, $fields);

    // 签名栏：按报告站点嵌入该站点校验/审核人员的手写签名（机制同校验记录）
    breath_valve_embed_signatures($zip, $newXml, $siteId);

    $dom = new DOMDocument();
    if (@$dom->loadXML($newXml) !== true) { $zip->close(); @unlink($tmp); return ''; }
    $zip->addFromString('word/document.xml', $newXml);
    $zip->close();
    return $tmp;
}
