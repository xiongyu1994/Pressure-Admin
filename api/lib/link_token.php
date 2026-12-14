<?php
/**
 * 公开入口的站点绑定令牌
 *
 * 背景：流水号改为「按站点独立递增」后，不同站点会出现相同的校验编号/委托单号。
 * report.php / record.php / ledger.php / commission_docx.php 这几个入口是扫码/下载用的
 * 公开接口（无登录态），原来「凭 code/id 取最新一条」会串到别的站点。
 *
 * 方案：列表接口在下发每一行数据时，附带一个服务端签发的令牌 st（sign token），
 * 令牌内容 = 资源类型 + 资源ID + 站点ID，用服务端密钥做 HMAC。
 * 前端把这些入口的 URL 都带上 st 参数；公开入口验签后按「资源ID + 站点ID」精确定位，
 * 猜编号（无令牌 / 伪造令牌）一律拒绝。
 *
 * 令牌只在服务端签发，前端无法伪造；不同站点对同一编号签出的令牌不同。
 */

/** 令牌签名密钥：优先环境变量，缺省用固定值（本地/测试服保持一致即可，正式服建议改环境变量） */
if (!function_exists('link_token_secret')) {
    function link_token_secret()
    {
        if (defined('LINK_TOKEN_SECRET') && LINK_TOKEN_SECRET) return LINK_TOKEN_SECRET;
        $env = function_exists('inspection_env')
            ? inspection_env('INSPECTION_LINK_TOKEN_SECRET', '')
            : (string) getenv('INSPECTION_LINK_TOKEN_SECRET');
        return $env !== '' ? $env : 'inspection-site-bind-2026';
    }
}

/**
 * 签发令牌
 * @param string $kind 资源类型：wo(工单) / co(委托单) / ledger(台账批量)
 * @param string $ids  资源标识：单个 id 或逗号分隔的多个 id
 * @param int    $siteId 站点ID
 */
function link_token_make($kind, $ids, $siteId)
{
    $payload = $kind . '|' . $ids . '|' . (int) $siteId;
    $sig = hash_hmac('sha256', $payload, link_token_secret());
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . $sig;
}

/**
 * 校验令牌
 * @param string $token
 * @param string $kind 期望的资源类型
 * @return array{ids:string, site_id:int}|null 验签失败返回 null
 */
function link_token_verify($token, $kind)
{
    $token = trim((string) $token);
    if ($token === '' || strpos($token, '.') === false) return null;
    list($body, $sig) = explode('.', $token, 2);
    $payload = base64_decode(strtr($body, '-_', '+/'), true);
    if ($payload === false) return null;
    $expect = hash_hmac('sha256', $payload, link_token_secret());
    if (!hash_equals($expect, $sig)) return null;
    $parts = explode('|', $payload);
    if (count($parts) !== 3 || $parts[0] !== $kind) return null;
    $siteId = (int) $parts[2];
    if ($siteId <= 0) return null;
    return ['ids' => $parts[1], 'site_id' => $siteId];
}

/** 从令牌里取出单个资源 id（用于按 id 精确定位） */
function link_token_one_id($token, $kind)
{
    $v = link_token_verify($token, $kind);
    if (!$v || !ctype_digit($v['ids'])) return null;
    return ['id' => (int) $v['ids'], 'site_id' => $v['site_id']];
}

/**
 * 令牌失败时的统一拒绝（HTML 入口用）
 * 提示文案不暴露「编号存在但令牌错误」，避免被用来枚举编号。
 */
function link_token_deny($htmlErrorFn)
{
    $htmlErrorFn('链接无效或已过期，请从系统内重新打开');
}
