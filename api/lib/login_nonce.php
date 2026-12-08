<?php
/**
 * 登录密码传输加密 —— 挑战值（nonce）生成与校验
 *
 * 背景：局域网 HTTP 环境无法上 HTTPS，登录密码若明文传输会被抓包看到。
 * 方案：挑战-响应。登录前前端先取一个服务端签名的一次性 nonce，
 *       再提交 md5(md5(明文密码) . nonce)；后端用数据库里的 md5 密码加 nonce 比对。
 *       网络中传输的既不是明文、也不是固定的 md5(password)，而是每次都不同的哈希。
 *
 * 本文件无状态（不依赖 session/cookie，兼容 CORS * 与 phpstudy CGI 多进程）：
 * nonce = base64( 时间戳 | 随机数 | 签名 )，签名由服务端密钥生成，校验时效 + 签名。
 */

if (!defined('LOGIN_NONCE_SECRET')) {
    define('LOGIN_NONCE_SECRET', 'pressure-monitor-login-nonce-2026');
}
/** nonce 有效期（秒）：过期后必须重新领取 */
if (!defined('LOGIN_NONCE_TTL')) {
    define('LOGIN_NONCE_TTL', 120);
}

/** 生成 nonce：base64("ts|rand|sign") */
function make_login_nonce()
{
    $ts = time();
    $rand = bin2hex(function_exists('random_bytes') ? random_bytes(8) : openssl_random_pseudo_bytes(8));
    $sign = md5(LOGIN_NONCE_SECRET . '|' . $ts . '|' . $rand);
    return base64_encode($ts . '|' . $rand . '|' . $sign);
}

/** 校验 nonce 是否有效（签名正确且未过期） */
function verify_login_nonce($nonce)
{
    if (!is_string($nonce) || $nonce === '') return false;
    $raw = base64_decode($nonce, true);
    if ($raw === false) return false;
    $parts = explode('|', $raw);
    if (count($parts) !== 3) return false;
    list($ts, $rand, $sign) = $parts;
    if (!ctype_digit($ts)) return false;
    if (abs(time() - (int)$ts) > LOGIN_NONCE_TTL) return false;
    $expect = md5(LOGIN_NONCE_SECRET . '|' . $ts . '|' . $rand);
    return function_exists('hash_equals') ? hash_equals($expect, $sign) : ($expect === $sign);
}

/**
 * 校验登录密码。
 * 加密提交（前端传 password=md5(md5(明文)+nonce) 且带合法 nonce）：
 *   用数据库里的 md5 密码加 nonce 重算后比对；
 * 明文提交（老客户端兼容）：沿用 md5(明文) 比对。
 * @param string $submitted 前端提交的 password 字段
 * @param string $dbMd5     数据库存储的 md5 密码
 * @param string $nonce     前端提交的 nonce（可能为空）
 * @return bool
 */
function check_login_password($submitted, $dbMd5, $nonce)
{
    if ($nonce && verify_login_nonce($nonce)) {
        return hash_equals(md5((string)$dbMd5 . $nonce), (string)$submitted);
    }
    // 兼容：未带 nonce 的老客户端仍按明文 md5 校验
    return hash_equals((string)$dbMd5, md5((string)$submitted));
}
