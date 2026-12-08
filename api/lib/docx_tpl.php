<?php
/** docx 模板填充共用工具（校验报告 report.php 与 校验记录 lib/record_docx.php 共用） */

/**
 * 按模板内图片描述符（docPr descr）反查它引用的 media 条目路径（如 word/media/image1.png）。
 * 找不到返回 ''。
 */
function media_by_descr($zip, $descr)
{
    $xml  = $zip->getFromName('word/document.xml');
    $rels = $zip->getFromName('word/_rels/document.xml.rels');
    if (!$xml || !$rels) return '';
    if (!preg_match('/descr="' . preg_quote($descr, '/') . '"[^>]*\/>.{0,900}?r:embed="(rId\d+)"/s', $xml, $m)) return '';
    $rid = $m[1];
    if (!preg_match('/Id="' . $rid . '"[^>]*Target="([^"]+)"/', $rels, $m2)) return '';
    return 'word/' . ltrim($m2[1], '/');
}

/**
 * 阶段 1：把被 Word 拆分进多个 run 的占位符合并成完整纯文本。
 * 例：`${erweima:width=2</w:t></w:r>...<w:t>1</w:t>...<w:t>mm}` → `${erweima:width=21mm:height=21mm}`
 * 合并结果放回第一个文本位置（XML 标签全部丢弃）。
 */
function normalize_placeholders($xml)
{
    $out = '';
    $i = 0;
    $len = strlen($xml);
    while (($pos = strpos($xml, '${', $i)) !== false) {
        $j = $pos + 2;
        $text = '';
        $end = -1;
        while ($j < $len) {
            $ch = $xml[$j];
            if ($ch === '<') {
                $close = strpos($xml, '>', $j);
                if ($close === false) break;
                $j = $close + 1;
                continue;
            }
            if ($ch === '}') { $end = $j; break; }
            if ($ch === '$') break;
            $text .= $ch;
            $j++;
        }
        if ($end === -1) {
            $out .= substr($xml, $i, $pos - $i + 2);
            $i = $pos + 2;
            continue;
        }
        // 整个区间（含中间标签）替换为纯占位符文本
        $out .= substr($xml, $i, $pos - $i) . '${' . $text . '}';
        $i = $end + 1;
    }
    $out .= substr($xml, $i);
    return $out;
}

/** 判断 $pos 是否处于某个 <w:t> 文本节点内部 */
function inside_text_node($xml, $pos)
{
    $open = strrpos(substr($xml, 0, $pos), '<w:t');
    if ($open === false) return false;
    $close = strrpos(substr($xml, 0, $pos), '</w:t>');
    return $close === false || $close < $open;
}

/**
 * 阶段 2：替换规整后的占位符（文本替换；模板内已无图片占位符，
 * rev_sec_sign 等图片名替换为空字符串）。
 */
function apply_placeholders($xml, $resolve)
{
    $i = 0;
    while (($pos = strpos($xml, '${', $i)) !== false) {
        $close = strpos($xml, '}', $pos);
        if ($close === false) break;
        $name = trim(substr($xml, $pos + 2, $close - $pos - 2));
        $val = $resolve($name);
        if ($val === null) {
            $i = $close + 1;
            continue;
        }
        $val = htmlspecialchars((string) $val, ENT_XML1);
        $xml = substr($xml, 0, $pos) . $val . substr($xml, $close + 1);
        $i = $pos + strlen($val);
    }
    return $xml;
}

/** 覆盖 zip 内指定 media 条目（先删后加，避免重复条目） */
function zip_replace_media($zip, $name, $bin)
{
    if ($zip->locateName($name) === false) return false;
    $zip->deleteName($name);
    $zip->addFromString($name, $bin);
    return true;
}

/**
 * 去掉签名 PNG 四周的空白/透明边距，并按 2:1 画布居中放置。
 *
 * 手写签名照片常把签名写在画布左侧一小块区域，直接塞进模板的 24mm×12mm
 * 图片框后，实际可见签名会小很多。这里裁到有效笔迹边界，再等比放大到
 * 图片框宽度、垂直居中，透明画布与模板 2:1 显示框一致，不会被 Word 拉伸变形。
 *
 * 无有效笔迹或 GD 不可用时原样返回（透明占位图也走这里）。
 */
function signature_fit_png($bin, $canvasW = 600, $canvasH = 300)
{
    if (!$bin || !function_exists('imagecreatefromstring')) return $bin;
    $src = @imagecreatefromstring($bin);
    if (!$src) return $bin;

    $w = imagesx($src);
    $h = imagesy($src);
    $minX = $w; $minY = $h; $maxX = -1; $maxY = -1;

    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($src, $x, $y);
            $a = ($c >> 24) & 0x7F;          // GD: 0=不透明，127=全透明
            $r = ($c >> 16) & 0xFF;
            $g = ($c >> 8) & 0xFF;
            $b = $c & 0xFF;
            if ($a >= 100) continue;         // 透明背景
            if ($r >= 235 && $g >= 235 && $b >= 235) continue; // 白色/近白背景
            if ($x < $minX) $minX = $x;
            if ($x > $maxX) $maxX = $x;
            if ($y < $minY) $minY = $y;
            if ($y > $maxY) $maxY = $y;
        }
    }

    if ($maxX < $minX || $maxY < $minY) {
        imagedestroy($src);
        return $bin;
    }

    $cropW = $maxX - $minX + 1;
    $cropH = $maxY - $minY + 1;
    $canvas = imagecreatetruecolor($canvasW, $canvasH);
    imagealphablending($canvas, false);
    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
    imagefilledrectangle($canvas, 0, 0, $canvasW - 1, $canvasH - 1, $transparent);
    imagesavealpha($canvas, true);

    // 等比缩放：优先铺满宽度，高度不足时垂直居中，避免签名被拉伸变形
    $scale = min($canvasW / $cropW, $canvasH / $cropH);
    $dstW = max(1, (int) round($cropW * $scale));
    $dstH = max(1, (int) round($cropH * $scale));
    $dstX = (int) round(($canvasW - $dstW) / 2);
    $dstY = (int) round(($canvasH - $dstH) / 2);

    imagecopyresampled($canvas, $src, $dstX, $dstY, $minX, $minY, $dstW, $dstH, $cropW, $cropH);
    ob_start();
    $ok = imagepng($canvas, null, 6);
    $out = ob_get_clean();
    imagedestroy($canvas);
    imagedestroy($src);

    return $ok && $out ? $out : $bin;
}

/**
 * 放大校验报告/记录里签名图片框（docPr descr = _ph_sign / _ph_sec）。
 * 在生成 docx 时对临时副本的 document.xml 调用，不改动模板原件。
 * $scale 放大倍数；$maxW/$maxH 为 mm 上限，防止签名溢出表格单元格导致排版错乱。
 */
function enlarge_signature_drawings($xml, $scale = 1.35, $maxW = 34, $maxH = 18)
{
    if (!$xml || $scale <= 1) return $xml;
    $emu = 36000; // 1mm = 36000 EMU
    $scaleTag = function ($tag) use ($scale, $maxW, $maxH, $emu) {
        $tag = preg_replace_callback('/cx="(\d+)"/', function ($e) use ($scale, $maxW, $emu) {
            return 'cx="' . min((int) round((int) $e[1] * $scale), (int) ($maxW * $emu)) . '"';
        }, $tag);
        $tag = preg_replace_callback('/cy="(\d+)"/', function ($e) use ($scale, $maxH, $emu) {
            return 'cy="' . min((int) round((int) $e[1] * $scale), (int) ($maxH * $emu)) . '"';
        }, $tag);
        return $tag;
    };
    $cb = function ($m) use ($scaleTag) {
        $block = $m[0];
        if (!preg_match('/descr="(_ph_sign|_ph_sec)"/', $block)) return $block;
        $block = preg_replace_callback('/<wp:extent\b[^>]*\/>/', function ($e) use ($scaleTag) {
            return $scaleTag($e[0]);
        }, $block);
        $block = preg_replace_callback('/<a:ext\b[^>]*\/>/', function ($e) use ($scaleTag) {
            return $scaleTag($e[0]);
        }, $block);
        return $block;
    };
    return preg_replace_callback('/<w:drawing\b.*?<\/w:drawing>/s', $cb, $xml);
}

/** 校验员签名图片绝对路径（sys_user.sign，无签名返回 ''） */
function inspector_sign_path($inspectorName)
{
    if (!$inspectorName) return '';
    try {
        $u = q_one('SELECT sign FROM sys_user WHERE name = ? AND is_del = 0 AND status = 1 ORDER BY id DESC LIMIT 1', [$inspectorName]);
        if ($u && !empty($u['sign'])) {
            $p = dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $u['sign']), '/');
            if (is_file($p)) return $p;
        }
    } catch (Exception $e) { /* 忽略 */ }
    return '';
}

/**
 * 审核员（审批栏）签名图片绝对路径。
 * 优先取身份=「审核员」且有签名图的最新账号；没有再退到身份含「审核」的（如录入审核）。
 * 无签名图返回 ''（运行时用透明图覆盖，审批栏留空）。
 */
function approver_sign_path()
{
    $rows = [];
    try {
        $rows = q_all(
            "SELECT sign FROM sys_user
              WHERE is_del = 0 AND status = 1 AND sign <> '' AND (identity = '审核员' OR identity LIKE '%审核%')
              ORDER BY (identity = '审核员') DESC, id DESC LIMIT 5"
        );
    } catch (Exception $e) { return ''; }
    foreach ($rows as $u) {
        if (empty($u['sign'])) continue;
        $p = dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $u['sign']), '/');
        if (is_file($p)) return $p;
    }
    return '';
}
