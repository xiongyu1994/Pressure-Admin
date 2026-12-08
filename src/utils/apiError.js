/**
 * 后端服务不可用时的统一提示文案与判定逻辑。
 *
 * 背景：后端未启动 / 接口路径 404 时，请求拿不到约定的 JSON 数据结构，
 * 页面若直接按「查询完成」提示会误导用户，这里统一抛错并提示。
 */

export const API_UNREACHABLE = '后端服务接口未连接，请检查后端服务是否已启动后重试'

/** 请求成功但响应不是约定的列表结构时使用 */
export class BackendUnavailableError extends Error {
  constructor() {
    super(API_UNREACHABLE)
    this.name = 'BackendUnavailableError'
  }
}

/** 同一文案短时间内只弹一次，避免多个页面/多个请求同时失败时堆叠重复提示 */
let lastNotify = { text: '', at: 0 }
function showOnce(notify, text) {
  if (!text) return
  const now = Date.now()
  if (text === lastNotify.text && now - lastNotify.at < 2500) return
  lastNotify = { text, at: now }
  // naive-ui 的 useMessage() 返回的是 { info, success, error, ... } 对象，不是函数
  if (typeof notify === 'function') notify(text)
  else if (typeof notify?.error === 'function') notify.error(text, { duration: 5000 })
}

/** 页面 catch 统一入口：后端未连接时用 request 层转换好的中文文案，业务错误用后端 msg */
export function notifyError(notify, e, fallback) {
  showOnce(notify, e?.message || fallback || '操作失败')
}

/**
 * 查询列表 catch 统一提示。
 * 后端未连接 / 非 JSON 响应统一提示固定文案；后端业务错误（code/msg）显示后端返回的原因。
 */
export function notifyQueryError(notify, e) {
  const status = e?.response?.status
  const code = Number(e?.code ?? e?.status ?? 0)
  const hasBizError = e?.code !== undefined || !!e?.msg
  const isTransportError =
    e instanceof BackendUnavailableError ||
    code === 404 || code >= 500 ||
    (!hasBizError && (!status || status === 404 || status >= 500))

  const text = isTransportError
    ? API_UNREACHABLE
    : hasBizError ? (e?.message || '请求失败，请稍后重试') : ''
  showOnce(notify, text)
}

/** 校验列表接口返回结构，避免把 404 / HTML 错误页当成空列表 */
export function requireListPayload(data) {
  if (!data || !Array.isArray(data.list)) {
    throw new BackendUnavailableError()
  }
  return data
}
