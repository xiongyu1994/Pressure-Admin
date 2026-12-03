<?php
/** xlsx 模板填充（委托单打印/下载；纯 ZipArchive + XML 操作，无需 Office 组件）
 *
 *  模板约定（模板管理 type='委托单' 的 xlsx，如 tpl_commission.xlsx）：
 *    - 头部字段（sharedStrings 文本，直接替换）：${code} ${cust_name} ${address}
 *      ${client} ${client_tel} ${signature_time}
 *    - 阀门行：唯一一行引用 __xxx__ 占位符的 <row>，按阀门数量复制并填值
 *      （__equip_type__ __id_no__ __is_new__ __vavle_model__ __diameter_nominal__
 *       __vavle_type__ __tag_no__ __working_media__ __working_temp__
 *       __working_press__ __set_press__ __order_code__）；
 *      占位单元格由 t="s"（共享字符串）转为 t="inlineStr"，每行独立填值
 *    - 签名图：${signature:width=60:height=30} 占位单元格 → 委托人签名 PNG
 *      以 oneCellAnchor 插入该工作表的 drawing（尺寸按占位符 width/height，mm）
 *
 *  生成逻辑与校验记录 lib/record_docx.php 平级，入口见 commission_docx.php。
 */

/** XML 文本转义 */
function xlsx_esc($v)
{
    return htmlspecialchars((string) $v, ENT_XML1 | ENT_COMPAT, 'UTF-8');
}

/** 解析 sharedStrings.xml → 索引数组（拼接 si 内全部 t 节点） */
function xlsx_shared_strings($xml)
{
    $out = [];
    if (preg_match_all('/<si(?:\s[^>]*)?>([\s\S]*?)<\/si>/', $xml, $m)) {
        foreach ($m[1] as $si) {
            preg_match_all('/<t(?:\s[^>]*)?>([^<]*)<\/t>/', $si, $tm);
            $t = implode('', $tm[1]);
            $out[] = html_entity_decode($t, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        }
    }
    return $out;
}

/** 列字母 → 0-based 列索引（A→0, F→5, AB→27） */
function xlsx_col_index($letters)
{
    $n = 0;
    for ($i = 0, $l = strlen($letters); $i < $l; $i++) {
        $n = $n * 26 + (ord($letters[$i]) - 64);
    }
    return $n - 1;
}

/** 单台阀门的占位符 → 值映射 */
function commission_xlsx_valve_values($v, $orderCode)
{
    return [
        '__equip_type__'       => (string) ($v['equip_type'] ?? ''),
        '__id_no__'            => (string) ($v['id_no'] ?? ''),
        '__is_new__'           => (string) ($v['is_new'] ?? ''),
        '__vavle_model__'      => (string) ($v['vavle_model'] ?? ''),
        '__diameter_nominal__' => (string) ($v['diameter_nominal'] ?? ''),
        '__vavle_type__'       => (string) ($v['vavle_type'] ?? ''),
        '__tag_no__'           => (string) ($v['tag_no'] ?? ''),
        '__working_media__'    => (string) ($v['working_media'] ?? ''),
        /* 温度未采集（空/默认“常温”）时以 “/” 展示 */
        '__working_temp__'     => (($t = trim((string) ($v['working_temp'] ?? ''))) === '' || $t === '常温') ? '/' : $t,
        '__working_press__'    => (string) ($v['working_press'] ?? ''),
        '__set_press__'        => (string) ($v['set_press'] ?? ''),
        '__order_code__'       => (string) ($orderCode ?: ''),
    ];
}

/** PNG 尺寸（IHDR），失败返回 null */
function xlsx_png_size($png)
{
    if (strlen($png) < 24 || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    $d = unpack('Nw/Nh', substr($png, 16, 8));
    return [(int) $d['w'], (int) $d['h']];
}

/**
 * 重写一行 <row> XML：行号改为 $newRowNo，单元格引用同步；
 * $phValues 非空时，命中的共享字符串占位单元格转为 inlineStr 填值；
 * $srcRowNo 提供时（模板行自身行号），行内公式 <f> 中指向该行的单元格引用
 * 同步改为新行号，并清空公式缓存值（配合 fullCalcOnLoad 打开时重算）。
 */
function xlsx_rewrite_row($rowXml, $newRowNo, $phValues, $phMap, $srcRowNo = null)
{
    $rowXml = preg_replace('/(<row\b[^>]*\br=")\d+(")/', '${1}' . $newRowNo . '${2}', $rowXml);
    return preg_replace_callback(
        '/<c\s+([^>]*?)(\/>|>([\s\S]*?)<\/c>)/',
        function ($m) use ($newRowNo, $phValues, $phMap, $srcRowNo) {
            $attrs = $m[1];
            $selfClose = $m[2][0] === '/';
            $inner = $m[3] ?? '';
            if (!preg_match('/\br="([A-Z]+)(\d+)"/', $attrs, $rm)) {
                return $m[0];
            }
            $col = $rm[1];
            $attrs = preg_replace('/\br="' . preg_quote($col, '/') . '\d+"/', 'r="' . $col . $newRowNo . '"', $attrs);
            /* 公式单元格：行内引用行号随行复制改写，清空缓存值待打开时重算 */
            if ($srcRowNo !== null && $srcRowNo !== (int) $newRowNo && preg_match('/<f>[\s\S]*?<\/f>/', $inner)) {
                $inner = preg_replace_callback(
                    '/<f>([\s\S]*?)<\/f>/',
                    function ($fm) use ($srcRowNo, $newRowNo) {
                        $f = preg_replace('/(\$?[A-Z]{1,3}\$?)' . $srcRowNo . '(?!\d)/', '${1}' . $newRowNo, $fm[1]);
                        return '<f>' . $f . '</f>';
                    },
                    $inner
                );
                $inner = preg_replace('/(<f>[\s\S]*?<\/f>)<v>[\s\S]*?<\/v>/', '$1<v></v>', $inner);
            }
            /* 占位单元格：t="s" 引用共享字符串索引 → inlineStr 填本行阀门的值 */
            if ($phValues
                && preg_match('/t="s"/', $attrs)
                && preg_match('/<v>(\d+)<\/v>/', $inner, $vm)) {
                foreach ($phMap as $ph => $pi) {
                    if ((int) $vm[1] === $pi) {
                        $attrs = preg_replace('/\s*t="s"/', '', $attrs);
                        $val = $phValues[$ph] ?? '';
                        return '<c r="' . $col . $newRowNo . '"' . $attrs . ' t="inlineStr">'
                            . '<is><t xml:space="preserve">' . xlsx_esc($val) . '</t></is></c>';
                    }
                }
            }
            return $selfClose
                ? '<c r="' . $col . $newRowNo . '"' . $attrs . '/>'
                : '<c r="' . $col . $newRowNo . '"' . $attrs . '>' . $inner . '</c>';
        },
        $rowXml
    );
}

/**
 * 填充委托单 xlsx 模板并写入 $outPath。
 * $c 委托单行（code/cust_name/address/client/client_tel/sign_img/sign_time/create_time）
 * $valves commission_valve 行数组；$orderCodes valve_id => 检验编号
 * $signPng 委托人签名 PNG 二进制（空则签名框留空）
 * $accSignPng 接收人（录入审核角色人员）签名 PNG 二进制（空则留空）
 * 返回 $outPath，失败返回 ''
 */
function build_commission_xlsx($c, $valves, $orderCodes, $tplPath, $outPath, $signPng = '', $accSignPng = '', $pdfBoost = 1.0)
{
    if (!is_file($tplPath) || !class_exists('ZipArchive')) return '';

    $zip = new ZipArchive();
    if ($zip->open($tplPath) !== true) return '';

    /* ---------- 1. sharedStrings：文本 → 索引 ---------- */
    $ssXml = (string) $zip->getFromName('xl/sharedStrings.xml');
    $strings = xlsx_shared_strings($ssXml);

    $phMap = [];       // __占位符__ => sharedStrings 索引
    /* 签名图占位符：signature=委托人（使用单位委托人签字） acc_sign=接收人（录入审核角色人员签名） */
    $sigPhs = [];
    foreach ($strings as $i => $t) {
        if (preg_match('/^__(\w+)__$/', $t, $m2)) {
            $phMap['__' . $m2[1] . '__'] = $i;
        } elseif (preg_match('/^\$\{(signature|acc_sign):(width=[\d.]+):(height=[\d.]+)\}$/', $t, $m3)) {
            $sigPhs[$m3[1]] = [
                'idx' => $i,
                'ph'  => $t,
                'w'   => (float) substr($m3[2], 6),
                'h'   => (float) substr($m3[3], 7),
                'col' => '',
                'row' => 0,
            ];
        }
    }
    if (!$phMap) { $zip->close(); return ''; }

    /* ---------- 2. 找含阀门占位行的工作表 ---------- */
    $sheetName = '';
    $nFiles = $zip->numFiles;
    for ($i = 0; $i < $nFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if (!preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) continue;
        $sx = (string) $zip->getFromName($n);
        foreach ($phMap as $pi) {
            if (preg_match('/<v>' . $pi . '<\/v>/', $sx)) { $sheetName = $n; break 2; }
        }
    }
    if ($sheetName === '') { $zip->close(); return ''; }
    $sheet = (string) $zip->getFromName($sheetName);

    /* ---------- 3. 定位阀门占位行 ---------- */
    $anyValveIdx = reset($phMap);
    $tplRowNo = 0;
    $tplRowXml = '';
    if (!preg_match_all('/<row\b[^>]*>(?:(?!<\/row>)[\s\S])*?<\/row>|<row\b[^>]*\/>/', $sheet, $rm)) {
        $zip->close();
        return '';
    }
    foreach ($rm[0] as $rx) {
        if (preg_match('/\br="(\d+)"/', $rx, $rn2) && preg_match('/<v>' . $anyValveIdx . '<\/v>/', $rx)) {
            $tplRowNo = (int) $rn2[1];
            $tplRowXml = $rx;
            break;
        }
    }
    if (!$tplRowNo) { $zip->close(); return ''; }

    /* 签名占位单元格定位（原始行号；在阀门行之后需随行偏移） */
    foreach ($sigPhs as $sname => $sp) {
        if (preg_match('/<c\s+r="([A-Z]+)(\d+)"[^>]*>\s*<v>' . $sp['idx'] . '<\/v>/s', $sheet, $sm)) {
            $sigPhs[$sname]['col'] = $sm[1];
            $sigPhs[$sname]['row'] = (int) $sm[2];
        }
    }

    /* ---------- 4. 重组 sheetData：占位行复制 N 份，其后行整体下移 ---------- */
    $n = max(1, count($valves));
    $shift = $n - 1;
    $newBody = '';
    $lastRowNo = $tplRowNo;
    foreach ($rm[0] as $rx) {
        if (!preg_match('/\br="(\d+)"/', $rx, $rn)) { $newBody .= $rx; continue; }
        $rno = (int) $rn[1];
        if ($rno < $tplRowNo) {
            $newBody .= $rx;
        } elseif ($rno === $tplRowNo) {
            foreach ($valves as $vi => $v) {
                $newRowNo = $rno + $vi;
                $vals = commission_xlsx_valve_values($v, $orderCodes[$v['id']] ?? '');
                $newBody .= xlsx_rewrite_row($rx, $newRowNo, $vals, $phMap);
                $lastRowNo = $newRowNo;
            }
        } else {
            $newBody .= xlsx_rewrite_row($rx, $rno + $shift, null, $phMap);
            $lastRowNo = $rno + $shift;
        }
    }
    $sheet = preg_replace('/<sheetData>[\s\S]*<\/sheetData>/', '<sheetData>' . $newBody . '</sheetData>', $sheet, 1);

    /* 合并单元格：阀门行之后的行号整体下移 */
    $sheet = preg_replace_callback(
        '/<mergeCell ref="([A-Z]+)(\d+):([A-Z]+)(\d+)"/',
        function ($m) use ($tplRowNo, $shift) {
            $a = (int) $m[2] > $tplRowNo ? (int) $m[2] + $shift : (int) $m[2];
            $b = (int) $m[4] > $tplRowNo ? (int) $m[4] + $shift : (int) $m[4];
            return '<mergeCell ref="' . $m[1] . $a . ':' . $m[3] . $b . '"';
        },
        $sheet
    );
    /* dimension 范围更新 */
    $sheet = preg_replace('/<dimension ref="[^"]*"/', '<dimension ref="A1:L' . $lastRowNo . '"', $sheet, 1);

    /* ---------- 5. sharedStrings 头部字段替换 ---------- */
    $headMap = [
        '${code}'            => (string) ($c['code'] ?? ''),
        '${cust_name}'       => (string) ($c['cust_name'] ?? ''),
        '${address}'         => (string) ($c['address'] ?? ''),
        '${client}'          => (string) ($c['client'] ?? ''),
        '${client_tel}'      => (string) ($c['client_tel'] ?? ''),
        '${signature_time}'  => (string) substr((string) (($c['sign_time'] ?? '') ?: ''), 0, 10),
        /* 接收人时间 = 委托单生成时间（只留年月日） */
        '${acc_time}'        => !empty($c['create_time']) ? date('Y-m-d', strtotime($c['create_time'])) : '',
    ];
    foreach ($headMap as $k => $v) {
        $ssXml = str_replace($k, xlsx_esc($v), $ssXml);
    }
    foreach ($sigPhs as $sp) $ssXml = str_replace($sp['ph'], '', $ssXml);  // 签名占位文本清空，图由 drawing 承担

    /* ---------- 6. 签名图插入 drawing ---------- */
    $newContents = [
        $sheetName          => $sheet,
        'xl/sharedStrings.xml' => $ssXml,
    ];
    /* signature=委托人签名 acc_sign=接收人（录入审核角色人员）签名 */
    $signPngs = [
        'signature' => [$signPng, 'xlsx_sign.png', 'sign'],
        'acc_sign'  => [$accSignPng, 'xlsx_acc_sign.png', 'acc_sign'],
    ];

    /* sheet rels → drawing 文件 */
    $sheetRels = preg_replace('#^(xl/worksheets/)(sheet\d+\.xml)$#', '$1_rels/$2.rels', $sheetName);
    $relsXml = (string) $zip->getFromName($sheetRels);
    $drawingName = '';
    if ($relsXml && preg_match('#<Relationship[^>]*Target="([^"]*drawings/[^"]+)"#', $relsXml, $dm)) {
        $t = preg_replace('#^\.\./#', '', $dm[1]);
        $drawingName = 'xl/' . ltrim($t, '/');
    }
    if ($drawingName !== '' && ($drXml = $zip->getFromName($drawingName)) !== false) {
        $drRelsName = 'xl/drawings/_rels/' . basename($drawingName) . '.rels';
        $drRels = (string) $zip->getFromName($drRelsName);
        if ($drRels === '') {
            $drRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';
        }
        $picId = 101;
        $ctAdded = false;
        foreach ($signPngs as $sname => $conf) {
            list($png, $mediaFile, $picName) = $conf;
            $sp = isset($sigPhs[$sname]) ? $sigPhs[$sname] : null;
            if (!$sp || $sp['col'] === '' || $sp['row'] <= 0 || $png === '') continue;

            preg_match_all('/Id="rId(\d+)"/', $drRels, $im2);
            $newRid = 'rId' . ((int) max($im2[1] ?: [0]) + 1);
            $drRels = str_replace(
                '</Relationships>',
                '<Relationship Id="' . $newRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' . $mediaFile . '"/></Relationships>',
                $drRels
            );

            /* 高度固定为占位符 height（mm，如 10.6=1.06cm），宽度按图片实际宽高比自适应（占位符 width 兜底）；
               $pdfBoost 供打印 PDF 专版反向补偿 fitToPage 缩放 */
            $dim = xlsx_png_size($png);
            $cy = (int) round($sp['h'] * 36000 * $pdfBoost);
            $cx = $dim ? (int) round($cy * $dim[0] / $dim[1]) : (int) round($sp['w'] * 36000 * $pdfBoost);
            $anchor = '<xdr:oneCellAnchor>'
                . '<xdr:from><xdr:col>' . xlsx_col_index($sp['col']) . '</xdr:col><xdr:colOff>19050</xdr:colOff>'
                . '<xdr:row>' . ($sp['row'] + $shift - 1) . '</xdr:row><xdr:rowOff>19050</xdr:rowOff></xdr:from>'
                . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>'
                . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="' . $picId . '" name="' . $picName . '"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
                . '<xdr:blipFill><a:blip r:embed="' . $newRid . '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . '<xdr:spPr><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic>'
                . '<xdr:clientData/></xdr:oneCellAnchor>';
            $drXml = str_replace('</xdr:wsDr>', $anchor . '</xdr:wsDr>', $drXml);
            $picId++;

            $newContents['xl/media/' . $mediaFile] = $png;

            /* [Content_Types].xml 确保有 png 声明 */
            if (!$ctAdded) {
                $ct = (string) $zip->getFromName('[Content_Types].xml');
                if (strpos($ct, 'Extension="png"') === false) {
                    $ct = str_replace('</Types>', '<Default Extension="png" ContentType="image/png"/></Types>', $ct);
                    $newContents['[Content_Types].xml'] = $ct;
                }
                $ctAdded = true;
            }
        }
        $newContents[$drawingName] = $drXml;
        $newContents[$drRelsName] = $drRels;
    }

    /* ---------- 7. 写输出 zip ---------- */
    $out = new ZipArchive();
    if ($out->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $zip->close();
        return '';
    }
    for ($i = 0; $i < $nFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || substr($name, -1) === '/') continue;
        $content = isset($newContents[$name]) ? $newContents[$name] : $zip->getFromName($name);
        if ($content === false) continue;
        $out->addFromString($name, $content);
    }
    foreach ($newContents as $name => $content) {
        if ($zip->getFromName($name) === false) {
            $out->addFromString($name, $content);
        }
    }
    $out->close();
    $zip->close();
    return is_file($outPath) ? $outPath : '';
}

/* ============================================================
 * 台账（tpl_ledger.xlsx）填充：一行 = 一台工单阀门
 *  模板约定：数据行（第 2 行）使用 ${字段名} 占位符（sharedStrings），
 *  含 ${bianhao} ${cust_name} ${order_code} ${inspector} 等；
 *  填充时按数据行数复制该行并填值，其后行（若有）整体下移。
 *  入口见 ledger.php。
 * ============================================================ */

/**
 * 台账单行占位符 → 值映射
 * $w 工单行（workorder w LEFT JOIN workorder_result r、commission c）；
 * $seq 序号（1 起）
 */
function ledger_row_values($w, $seq)
{
    /* 下次校验日期 = 校验日期 + 周期年 − 1 天（与报告/打标口径一致） */
    $day = substr((string) ($w['inspector_time'] ?? ''), 0, 10);
    $next = '';
    if ($day !== '' && ($ts = strtotime($day)) !== false) {
        $years = max(1, (int) ($w['period_years'] ?? 1));
        $next = date('Y-m-d', strtotime("+{$years} years -1 day", $ts));
    }

    /* 结果字段优先，缺失回退工单阀门快照字段 */
    $reqSet = ($w['r_set_press'] ?? null) !== null && (string) $w['r_set_press'] !== ''
        ? $w['r_set_press'] : ($w['set_press'] ?? '');
    $realSet = ($w['r_testing_pressure3'] ?? null) !== null && (string) $w['r_testing_pressure3'] !== ''
        ? $w['r_testing_pressure3'] : $reqSet;
    $tight = ($w['r_tightness_press'] ?? null) !== null && (string) $w['r_tightness_press'] !== ''
        ? $w['r_tightness_press'] : ($w['tightness_press'] ?? '');
    $media = ($w['r_test_media'] ?? null) !== null && (string) $w['r_test_media'] !== ''
        ? $w['r_test_media'] : ($w['test_media'] ?? '');
    $parity = ($w['r_parity'] ?? null) !== null && (string) $w['r_parity'] !== ''
        ? $w['r_parity'] : ($w['parity'] ?? '');

    return [
        '${bianhao}'              => (string) $seq,                                 // 序号
        '${cust_name}'            => (string) ($w['cust_name'] ?? ''),
        '${client}'               => (string) ($w['client'] ?? ''),
        '${client_tel}'           => (string) ($w['client_tel'] ?? ''),
        '${address}'              => (string) ($w['c_address'] ?? ''),
        '${sn}'                   => (string) ($w['sn'] ?? ''),                     // 编号 / 校验标牌号
        '${vavle_model}'          => (string) ($w['vavle_model'] ?? ''),
        '${manu_no}'              => (string) ($w['manu_no'] ?? ''),
        '${vavle_type}'           => (string) ($w['vavle_type'] ?? ''),
        '${id_no}'                => (string) ($w['id_no'] ?? ''),
        '${protected_equip_type}' => (string) ($w['protected_equip_type'] ?? ''),
        '${tag_no}'               => (string) ($w['tag_no'] ?? ''),
        '${working_media}'        => (string) ($w['working_media'] ?? ''),
        '${manufacturer}'         => (string) ($w['manufacturer'] ?? ''),
        '${press_nominal}'        => (string) ($w['press_nominal'] ?? ''),
        '${license_no}'           => (string) ($w['license_no'] ?? ''),
        '${press_class_range_min}' => (string) ($w['press_class_range_min'] ?? ''),
        '${press_class_range_max}' => (string) ($w['press_class_range_max'] ?? ''),
        '${manu_date}'            => (string) ($w['manu_date'] ?? ''),
        '${parity}'               => (string) $parity,
        '${test_media}'           => (string) $media,
        '${seat_size}'            => (string) ($w['seat_size'] ?? ''),
        '${diameter_nominal}'     => (string) ($w['diameter_nominal'] ?? ''),
        '${working_press}'        => (string) ($w['working_press'] ?? ''),
        '${set_press}'            => (string) $reqSet,
        '${set_pressure3}'        => (string) $realSet,
        '${tightness_press}'      => (string) $tight,
        '${test_status_text}'     => (string) ($w['r_test_status'] ?? ''),
        '${inspector_time}'       => $day,
        '${last_inspector_time}'  => $next,                                          // 下次校验日期
        '${order_code}'           => (string) ($w['order_code'] ?? ''),              // 校验报告编号
        '${inspector}'            => (string) ($w['inspector'] ?? ''),
    ];
}

/**
 * 填充台账 xlsx 模板并写入 $outPath。
 * $dataRows 工单行数组（按打印顺序）；返回 $outPath，失败返回 ''
 */
function build_ledger_xlsx($dataRows, $tplPath, $outPath)
{
    if (!is_file($tplPath) || !class_exists('ZipArchive') || !$dataRows) return '';

    $zip = new ZipArchive();
    if ($zip->open($tplPath) !== true) return '';

    /* ---------- 1. sharedStrings：${占位符} → 索引 ---------- */
    $ssXml = (string) $zip->getFromName('xl/sharedStrings.xml');
    $strings = xlsx_shared_strings($ssXml);
    $phMap = [];
    foreach ($strings as $i => $t) {
        if (preg_match('/^\$\{(\w+)\}$/', $t, $m)) {
            $phMap['${' . $m[1] . '}'] = $i;
        }
    }
    if (!$phMap) { $zip->close(); return ''; }

    /* ---------- 2. 找含占位行的工作表 ---------- */
    $sheetName = '';
    $nFiles = $zip->numFiles;
    for ($i = 0; $i < $nFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if (!preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) continue;
        $sx = (string) $zip->getFromName($n);
        foreach ($phMap as $pi) {
            if (preg_match('/<v>' . $pi . '<\/v>/', $sx)) { $sheetName = $n; break 2; }
        }
    }
    if ($sheetName === '') { $zip->close(); return ''; }
    $sheet = (string) $zip->getFromName($sheetName);

    /* ---------- 3. 定位占位行（首个含 ${} 的 <row>） ---------- */
    $anyIdx = reset($phMap);
    $tplRowNo = 0;
    $tplRowXml = '';
    if (!preg_match_all('/<row\b[^>]*>(?:(?!<\/row>)[\s\S])*?<\/row>|<row\b[^>]*\/>/', $sheet, $rm)) {
        $zip->close();
        return '';
    }
    foreach ($rm[0] as $rx) {
        if (preg_match('/\br="(\d+)"/', $rx, $rn) && preg_match('/<v>' . $anyIdx . '<\/v>/', $rx)) {
            $tplRowNo = (int) $rn[1];
            $tplRowXml = $rx;
            break;
        }
    }
    if (!$tplRowNo) { $zip->close(); return ''; }

    /* ---------- 4. 重组 sheetData：占位行按数据行数复制，其后行下移 ---------- */
    $n = count($dataRows);
    $shift = $n - 1;
    $newBody = '';
    $lastRowNo = $tplRowNo;
    foreach ($rm[0] as $rx) {
        if (!preg_match('/\br="(\d+)"/', $rx, $rn)) { $newBody .= $rx; continue; }
        $rno = (int) $rn[1];
        if ($rno < $tplRowNo) {
            $newBody .= $rx;
        } elseif ($rno === $tplRowNo) {
            foreach ($dataRows as $di => $w) {
                $vals = ledger_row_values($w, $di + 1);
                $newBody .= xlsx_rewrite_row($rx, $rno + $di, $vals, $phMap, $tplRowNo);
                $lastRowNo = $rno + $di;
            }
        } else {
            $newBody .= xlsx_rewrite_row($rx, $rno + $shift, null, $phMap, $tplRowNo);
            $lastRowNo = $rno + $shift;
        }
    }
    $sheet = preg_replace('/<sheetData>[\s\S]*<\/sheetData>/', '<sheetData>' . $newBody . '</sheetData>', $sheet, 1);

    /* 合并单元格：占位行之后的行号下移 */
    $sheet = preg_replace_callback(
        '/<mergeCell ref="([A-Z]+)(\d+):([A-Z]+)(\d+)"/',
        function ($m) use ($tplRowNo, $shift) {
            $a = (int) $m[2] > $tplRowNo ? (int) $m[2] + $shift : (int) $m[2];
            $b = (int) $m[4] > $tplRowNo ? (int) $m[4] + $shift : (int) $m[4];
            return '<mergeCell ref="' . $m[1] . $a . ':' . $m[3] . $b . '"';
        },
        $sheet
    );

    /* dimension：把结束行号改为最后一行 */
    $sheet = preg_replace_callback(
        '/<dimension ref="([A-Z]+)(\d+):([A-Z]+)(\d+)"/',
        function ($m) use ($lastRowNo) {
            return '<dimension ref="' . $m[1] . $m[2] . ':' . $m[3] . max((int) $m[4], $lastRowNo) . '"';
        },
        $sheet
    );

    /* ---------- 5. 打印页面设置：A4 横向 + 按宽度缩放为一页（34 列台账必配） ---------- */
    if (strpos($sheet, '<pageSetup') === false) {
        $setup = '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
        if (preg_match('/<pageMargins[^>]*\/>/', $sheet)) {
            $sheet = preg_replace('/(<pageMargins[^>]*\/>)/', '$1' . $setup, $sheet, 1);
        } else {
            $sheet = str_replace('</worksheet>', $setup . '</worksheet>', $sheet);
        }
        /* fitToPage 总开关：sheetPr 已存在则补 pageSetUpPr，否则新建（sheetPr 须为 worksheet 首个子元素） */
        if (preg_match('/<sheetPr\s*\/>/', $sheet)) {
            $sheet = preg_replace('/<sheetPr\s*\/>/', '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>', $sheet, 1);
        } elseif (preg_match('/<sheetPr>/',
            $sheet
        ) && strpos($sheet, '<pageSetUpPr') === false) {
            $sheet = preg_replace('/<sheetPr>/', '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>', $sheet, 1);
        } elseif (strpos($sheet, '<sheetPr') === false && preg_match('/(<worksheet\b[^>]*>)/', $sheet)) {
            $sheet = preg_replace('/(<worksheet\b[^>]*>)/', '$1<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>', $sheet, 1);
        }
    }

    /* ---------- 6. 写输出 zip（公式单元格打开时强制重算） ---------- */
    $wbXml = (string) $zip->getFromName('xl/workbook.xml');
    if ($wbXml !== '') {
        if (preg_match('/<calcPr\b[^>]*\/>/', $wbXml)) {
            if (strpos($wbXml, 'fullCalcOnLoad') === false) {
                $wbXml = preg_replace('/(<calcPr\b[^>]*)\/>/', '$1 fullCalcOnLoad="1"/>', $wbXml, 1);
            }
        } else {
            $wbXml = str_replace('</workbook>', '<calcPr calcId="0" fullCalcOnLoad="1"/></workbook>', $wbXml);
        }
    }
    $out = new ZipArchive();
    if ($out->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $zip->close();
        return '';
    }
    for ($i = 0; $i < $nFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || substr($name, -1) === '/') continue;
        if ($name === $sheetName) {
            $content = $sheet;
        } elseif ($name === 'xl/workbook.xml' && $wbXml !== '') {
            $content = $wbXml;
        } else {
            $content = $zip->getFromName($name);
        }
        if ($content === false) continue;
        $out->addFromString($name, $content);
    }
    $out->close();
    $zip->close();
    return is_file($outPath) ? $outPath : '';
}
