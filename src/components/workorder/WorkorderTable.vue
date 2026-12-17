<script setup>
import { ref, reactive, computed, h, onMounted, watch } from 'vue'
import { useMessage, useDialog } from 'naive-ui'
import { NButton, NSpace, NTag, NPopconfirm } from 'naive-ui'
import { FilterOutline, Search as SearchIcon, Refresh as RefreshIcon } from '@vicons/ionicons5'
import { useBusinessStore, WORKORDER_STATUS } from '@/store/business'
import { hasPerm } from '@/utils/permission'
import { notifyQueryError, notifyError } from '@/utils/apiError'
import { printPdfUrls, downloadTxt, printPdfUrl} from '@/utils/print'
import request, { API_BASE } from '@/utils/request'
import SubmitResultModal from './SubmitResultModal.vue'
import BatchSubmitResultModal from './BatchSubmitResultModal.vue'
import WorkorderDetail from './WorkorderDetail.vue'

const props = defineProps({
  /** 当前页面状态：rejected / wait / inspection / audit / approval / print / done */
  status: { type: String, required: true },
  /** 是否显示退回原因列 */
  showRejectReason: { type: Boolean, default: false },
  /** 是否显示校验人/校验时间列 */
  showInspector: { type: Boolean, default: false },
  /** 是否显示批量打印工具栏 */
  batchPrint: { type: Boolean, default: false },
  /** 超管全站点页面：显示站点筛选下拉与站点列（仅超管可见的页面使用） */
  showSite: { type: Boolean, default: false }
})

const message = useMessage()
const dialog = useDialog()
const store = useBusinessStore()

/** 公开报告入口的站点令牌参数：列表行由后端按 id+site 签发，拼链接时必须带上，
 *  否则站点独立编号后同编号会串到别的站点（或被判为多条记录拒绝）。 */
const stParam = (row) => (row?.st ? `&st=${encodeURIComponent(row.st)}` : '')

/* 工单相关页面共用本组件：进入页面时按当前状态 + 分页参数查工单列表 */
const pagination = reactive({
  page: 1,
  pageSize: 20,
  itemCount: 0,
  showSizePicker: true,
  showQuickJumper: true,
  pageSizes: [15, 20, 30, 60, 100, 200, 300, 500],
  prefix: ({ itemCount }) => `共 ${itemCount} 条`,
  onChange: (page) => {
    pagination.page = page
    doFetch()
  },
  onUpdatePageSize: (size) => {
    pagination.pageSize = size
    pagination.page = 1
    doFetch()
  }
})

watch(
  () => store.workorderTotal,
  (v) => {
    pagination.itemCount = v
  }
)

/** 把筛选条件转成接口参数（服务端过滤） */
function queryParams() {
  const p = {
    status: props.status,
    page: pagination.page,
    limit: pagination.pageSize
  }
  if (filters.code) p.code = filters.code
  if (filters.orderCode) p.orderCode = filters.orderCode
  if (filters.custName) p.custName = filters.custName
  if (filters.manuNo) p.manuNo = filters.manuNo
  if (props.showSite && filters.siteId) p.siteId = filters.siteId
  if (filters.dateRange && filters.dateRange.length === 2) {
    p.dateStart = fmtDay(filters.dateRange[0])
    p.dateEnd = fmtDay(filters.dateRange[1])
  }
  return p
}

/** 时间戳 → YYYY-MM-DD（本地时区，避免 toISOString 时区偏移） */
function fmtDay(ts) {
  const d = new Date(ts)
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${d.getFullYear()}-${m}-${day}`
}

async function doFetch() {
  try {
    await store.fetchWorkorders(queryParams())
    return true
  } catch (e) {
    notifyQueryError(message, e)
    return false
  }
}

onMounted(() => {
  pagination.page = 1
  doFetch()
  if (props.showSite) loadSiteOptions()
})

/** 站点下拉选项（超管全站点页面用）：站点列表接口本身按站点隔离，超管可见全部 */
const siteOptions = ref([])

async function loadSiteOptions() {
  try {
    const data = await request.get('/system/site/list', { page: 1, limit: 200 })
    siteOptions.value = (data.list || []).map((s) => ({ label: s.name, value: s.id }))
  } catch {}
}

/* ---------------- 筛选 ---------------- */
const filters = reactive({
  code: '',
  orderCode: '',
  custName: '',
  manuNo: '',
  siteId: null,
  dateRange: null
})

async function doSearch() {
  pagination.page = 1
  // 请求失败（后端未连接 / 接口 404）时不提示「查询完成」
  if (await doFetch()) message.success('查询完成')
}

async function resetSearch() {
  filters.code = ''
  filters.orderCode = ''
  filters.custName = ''
  filters.manuNo = ''
  filters.siteId = null
  filters.dateRange = null
  pagination.page = 1
  await doFetch()
}

/** 服务端排序：orderCode / setPress / updateTime / code 后端均支持 */
function handleSorter(state) {
  pagination.page = 1
  if (!state || !state.order || state.order === false) {
    store.fetchWorkorders({ sortField: '', sortOrder: '', page: 1 }).catch(() => {})
    return
  }
  store.fetchWorkorders({
    sortField: state.columnKey,
    sortOrder: state.order === 'ascend' ? 'asc' : 'desc',
    page: 1
  }).catch(() => {})
}

const list = computed(() => store.workorders)

/* ---------------- 列定义 ---------------- */
/** 可选项（默认隐藏，可从“可选项”中勾选显示） */
const extraCols = [
  { label: '设备类型', value: 'equipType' },
  { label: '密封试验压力MPa', value: 'tightnessPress' },
  { label: '安装位置', value: 'tagNo' },
  { label: '安全阀型号', value: 'vavleModel' },
  { label: '制造单位', value: 'manufacturer' },
  { label: '制造许可证号', value: 'licenseNo' },
  { label: '工作介质', value: 'workingMedia' },
  { label: '公称通径mm', value: 'diameterNominal' },
  { label: '流道直径mm', value: 'seatSize' },
  { label: '公称压力MPa', value: 'pressNominal' },
  { label: '工作压力MPa', value: 'workingPress' },
  { label: '安全阀类型', value: 'vavleType' },
  { label: '出厂日期', value: 'manuDate' },
  { label: '压力级别范围MPa', value: 'pressClassRange' },
  { label: '被保护设备种类', value: 'protectedEquipType' },
  { label: '使用单位联系人', value: 'client' },
  { label: '使用单位联系电话', value: 'clientTel' },
  { label: '设备代码', value: 'idNo' }
]
const visibleExtra = ref(['idNo', 'client', 'clientTel'])

const extraFieldMap = {
  equipType: { key: 'equipType', title: '设备类型' },
  tightnessPress: { key: 'tightnessPress', title: '密封试验压力MPa' },
  tagNo: { key: 'tagNo', title: '安装位置' },
  vavleModel: { key: 'vavleModel', title: '安全阀型号' },
  manufacturer: { key: 'manufacturer', title: '制造单位' },
  licenseNo: { key: 'licenseNo', title: '制造许可证号' },
  workingMedia: { key: 'workingMedia', title: '工作介质' },
  diameterNominal: { key: 'diameterNominal', title: '公称通径mm' },
  seatSize: { key: 'seatSize', title: '流道直径mm' },
  pressNominal: { key: 'pressNominal', title: '公称压力MPa' },
  workingPress: { key: 'workingPress', title: '工作压力MPa' },
  vavleType: { key: 'vavleType', title: '安全阀类型' },
  manuDate: { key: 'manuDate', title: '出厂日期' },
  pressClassRange: {
    title: '压力级别范围MPa',
    render(row) {
      return `${row.pressClassRangeMin ?? '-'} - ${row.pressClassRangeMax ?? '-'}`
    }
  },
  protectedEquipType: { key: 'protectedEquipType', title: '被保护设备种类' },
  client: { key: 'client', title: '使用单位联系人' },
  clientTel: { key: 'clientTel', title: '使用单位联系电话' },
  idNo: { key: 'idNo', title: '设备代码' }
}

/* ---------------- 行操作 ---------------- */
const checkedKeys = ref([])

const columns = computed(() => {
  const cols = [
    {
      title: '操作',
      key: 'actions',
      fixed: 'left',
      width: opWidth.value,
      render(row) {
        return h(NSpace, { size: 4 }, { default: () => renderRowOps(row) })
      }
    },
    { type: 'selection' ,fixed: 'left',},
    {
      title: '状态',
      key: 'status',
      fixed: 'left',
      width: 90,
      render(row) {
        const s = WORKORDER_STATUS[row.status]
        return h(NTag, { type: s.type, size: 'small', bordered: false }, { default: () => s.label })
      }
    }
  ]
  if (props.showRejectReason) {
    cols.push({ title: '退回原因', key: 'rejectReason',   minWidth: 160, ellipsis: { tooltip: true } })
  }
  if (props.showSite) {
    cols.push({ title: '站点', key: 'siteName', width: 110, ellipsis: { tooltip: true } })
  }
  cols.push(
    { title: '检验编号', key: 'orderCode', width: 130, fixed: 'left', sorter: 'default', ellipsis: { tooltip: true } },
    { title: '要求整定压力MPa', key: 'setPress', width: 130, sorter: 'default' }
  )
  if (props.showInspector) {
    cols.push(
      { title: '校验人', key: 'inspector', width: 100, ellipsis: { tooltip: true } },
      { title: '校验时间', key: 'inspectorTime', width: 150 }
    )
  }
  cols.push(
    { title: '状态时间', key: 'updateTime', width: 150, sorter: 'default' },
    { title: '委托单号', key: 'code', width: 150, sorter: 'default', ellipsis: { tooltip: true } },
    { title: '出厂编号', key: 'manuNo', width: 120, ellipsis: { tooltip: true } }
  )
  visibleExtra.value.forEach((k) => {
    const def = extraFieldMap[k]
    if (def) cols.push({ key: k, title: def.title, minWidth: 110, render: def.render })
  })
  if (props.status === 'all') {
    cols.push({ title: '使用单位', key: 'custName', minWidth: 180, ellipsis: { tooltip: true } })
  } else {
    cols.push({ title: '使用单位', key: 'custName', minWidth: 180, ellipsis: { tooltip: true } })
  }
  /* 所有列支持拖拽调整宽度（勾选列除外） */
  return cols.map((c) => (c.type === 'selection' ? c : { ...c, resizable: true }))
})

const opWidth = computed(() =>
  props.status === 'audit' || props.status === 'approval'
    ? 170
    : props.status === 'print' || props.status === 'done'
      ? 200
      : 150
)

/** 表格横向滚动宽度 = 各列宽度之和（width 优先，其次 minWidth，缺省 120） */
const scrollX = computed(() =>
  columns.value.reduce((sum, c) => sum + (c.width ?? c.minWidth ?? 120), 0)
)

/** 审核 / 审批页：通过 / 退回权限 */
function gatePerms() {
  return props.status === 'audit'
    ? { pass: 'workorder:audit:pass', reject: 'workorder:audit:reject' }
    : { pass: 'workorder:approval:pass', reject: 'workorder:approval:reject' }
}
function gateStore() {
  return props.status === 'audit' ? 'auditWorkorders' : 'approveWorkorders'
}
const passLabel = computed(() => (props.status === 'approval' ? '审批通过' : '通过'))

/** 打印 / 导出权限：待打印页与已完成页分别授权；全站点已完成页使用独立权限标识 */
function printPerm() {
  if (props.status === 'done') return props.showSite ? 'workorder:allSite:print' : 'workorder:all:print'
  return 'workorder:print:print'
}
function exportPerm() {
  if (props.status === 'done') return props.showSite ? 'workorder:allSite:export' : 'workorder:all:export'
  return 'workorder:print:export'
}

function renderRowOps(row) {
  const ops = [
    h(
      NButton,
      { size: 'tiny', type: 'primary', quaternary: true, onClick: () => viewRow(row) },
      { default: () => '查看' }
    )
  ]
  if (props.status === 'wait' && hasPerm('workorder:wait:submit')) {
    ops.push(
      h(
        NPopconfirm,
        { onPositiveClick: () => handleSubmit(row) },
        {
          trigger: () =>
            h(NButton, { size: 'tiny', type: 'info', quaternary: true }, { default: () => '提交' }),
          default: () => `确认要提交「${row.orderCode}」进入检验中吗？`
        }
      )
    )
  }
  if (props.status === 'inspection' && hasPerm('workorder:inspection:result')) {
    ops.push(
      h(
        NButton,
        { size: 'tiny', type: 'info', quaternary: true, onClick: () => openSubmitResult(row) },
        { default: () => '提交结果' }
      )
    )
  }
  if ((props.status === 'audit' || props.status === 'approval') && hasPerm(gatePerms().pass)) {
    ops.push(
      h(
        NPopconfirm,
        { onPositiveClick: () => handleGate([row.id], true) },
        {
          trigger: () =>
            h(NButton, { size: 'tiny', type: 'success', quaternary: true }, { default: () => passLabel.value }),
          default: () => `确认${passLabel.value}「${row.orderCode}」吗？`
        }
      )
    )
  }
  if ((props.status === 'audit' || props.status === 'approval') && hasPerm(gatePerms().reject)) {
    ops.push(
      h(
        NButton,
        { size: 'tiny', type: 'error', quaternary: true, onClick: () => openReject([row.id]) },
        { default: () => '退回' }
      )
    )
  }
  if (props.status === 'rejected' && hasPerm('workorder:reject:resubmit')) {
    ops.push(
      h(
        NPopconfirm,
        { onPositiveClick: () => handleResubmit(row) },
        {
          trigger: () =>
            h(NButton, { size: 'tiny', type: 'warning', quaternary: true }, { default: () => '编辑' }),
          default: () => `确认修改后重新提交「${row.orderCode}」到待检验吗？`
        }
      )
    )
  }
  if ((props.status === 'print' || props.status === 'done') && hasPerm(printPerm())) {
    ops.push(
      h(
        NButton,
        { size: 'tiny', type: 'primary', quaternary: true, onClick: () => openReportDialog(row) },
        { default: () => '校验报告' }
      ),
      h(
        NButton,
        { size: 'tiny', type: 'primary', quaternary: true, onClick: () => openRecordDialog(row) },
        { default: () => '校验记录' }
      )
    )
  }
  return ops
}

/* ---------------- 弹窗 ---------------- */
const detailShow = ref(false)
const detailRow = ref(null)

function viewRow(row) {
  detailRow.value = row
  detailShow.value = true
}

const submitShow = ref(false)
const submitRow = ref(null)

function openSubmitResult(row) {
  submitRow.value = row
  submitShow.value = true
}

async function handleSubmit(row) {
  try {
    await store.submitWorkorder(row.id)
    message.success(`「${row.orderCode}」已提交进入检验中`)
  } catch (e) {
    notifyError(message, e, '提交失败')
  }
}

async function handleResubmit(row) {
  try {
    await store.resubmitWorkorder(row.id)
    message.success(`「${row.orderCode}」已重新提交到待检验`)
  } catch (e) {
    notifyError(message, e, '重新提交失败')
  }
}

/* ---------------- 审核 / 审批 ---------------- */
const gateLoading = ref(false)

async function handleGate(ids, pass, reason = '') {
  if (gateLoading.value) return
  gateLoading.value = true
  const codes = list.value
    .filter((w) => ids.includes(w.id))
    .map((r) => r.orderCode)
    .join('、')
  try {
    await store[gateStore()](ids, pass, reason)
    message.success(pass ? `已${passLabel.value}：${codes}` : `已退回：${codes}`)
    checkedKeys.value = checkedKeys.value.filter((k) => !ids.includes(k))
  } catch (e) {
    notifyError(message, e, '操作失败')
  } finally {
    gateLoading.value = false
  }
}

/** 退回原因弹窗 */
const rejectShow = ref(false)
const rejectIds = ref([])
const rejectReason = ref('')

function openReject(ids) {
  rejectIds.value = ids
  rejectReason.value = ''
  rejectShow.value = true
}

async function confirmReject() {
  if (!rejectReason.value.trim()) {
    message.warning('请填写退回原因')
    return
  }
  await handleGate(rejectIds.value, false, rejectReason.value.trim())
  if (rejectIds.value.length) rejectShow.value = false
}

function batchGate(pass) {
  const ids = checkedKeys.value.filter((k) => list.value.some((w) => w.id === k))
  if (!ids.length) {
    message.warning('请先勾选工单')
    return
  }
  if (pass) {
    handleGate(ids, true)
  } else {
    openReject(ids)
  }
}

/* ---------------- 检验中批量提交结果 ---------------- */
const batchResultShow = ref(false)

function openBatchSubmitResult() {
  const rows = list.value.filter((w) => checkedKeys.value.includes(w.id))
  if (!rows.length) {
    message.warning('请先勾选工单')
    return
  }
  batchResultShow.value = true
}

/* ---------------- 待检验批量提交 ---------------- */
const batchSubmitLoading = ref(false)

async function batchSubmit() {
  const ids = checkedKeys.value.filter((k) => list.value.some((w) => w.id === k))
  if (!ids.length) {
    message.warning('请先勾选工单')
    return
  }
  if (batchSubmitLoading.value) return
  batchSubmitLoading.value = true
  const codes = list.value
    .filter((w) => ids.includes(w.id))
    .map((r) => r.orderCode)
    .join('、')
  try {
    await store.batchSubmitWorkorders(ids)
    message.success(`已批量提交：${codes}`)
    checkedKeys.value = []
  } catch (e) {
    notifyError(message, e, '批量提交失败')
  } finally {
    batchSubmitLoading.value = false
  }
}

async function markPrintedSafe(ids) {
  try {
    await store.markPrinted(ids)
  } catch (e) {
    notifyError(message, e, '打印状态更新失败')
  }
}

/* ---------------- 校验报告：打印 / 下载 docx ---------------- */
const reportShow = ref(false)
const reportRow = ref(null)
const docxLoading = ref(false)
const recordLoading = ref(false)

function openReportDialog(row) {
  reportRow.value = row
  reportShow.value = true
}

/** 打印校验报告：后端 docx 转 PDF 后调起打印（与下载 docx 同款模板样式） */
async function confirmPrintReport() {
  const row = reportRow.value
  if (!row || docxLoading.value) return
  docxLoading.value = true
  try {
    await printPdfUrl(
      `${API_BASE}/report.php?code=${encodeURIComponent(row.orderCode)}${stParam(row)}&fmt=pdf`,
      `校验报告_${row.orderCode}`
    )
    reportShow.value = false
    if (props.status === 'print') markPrintedSafe(row.id)
  } catch (e) {
    notifyError(message, e, '打印失败')
  } finally {
    docxLoading.value = false
  }
}

/* ---------------- 校验记录：打印 / 下载 docx（与校验报告弹窗同款） ---------------- */
const recordShow = ref(false)
const recordRow = ref(null)

function openRecordDialog(row) {
  recordRow.value = row
  recordShow.value = true
}

/** 打印校验记录：后端 docx 转 PDF 后调起打印（与下载 docx 同款模板样式） */
async function confirmPrintRecord() {
  const row = recordRow.value
  if (!row || recordLoading.value) return
  recordLoading.value = true
  try {
    await printPdfUrl(
      `${API_BASE}/record.php?code=${encodeURIComponent(row.orderCode)}${stParam(row)}&fmt=pdf`,
      `校验记录_${row.orderCode}`
    )
    recordShow.value = false
    if (props.status === 'print') markPrintedSafe(row.id)
  } catch (e) {
    notifyError(message, e, '打印失败')
  } finally {
    recordLoading.value = false
  }
}

/** 下载 B 端模板生成的校验报告 docx（二维码/签名/数据已填充） */
async function downloadReportDocx() {
  const row = reportRow.value
  if (!row || docxLoading.value) return
  docxLoading.value = true
  try {
    const url = `${API_BASE}/report.php?code=${encodeURIComponent(row.orderCode)}${stParam(row)}&fmt=docx`
    const res = await fetch(url)
    const ct = res.headers.get('content-type') || ''
    if (!res.ok || !ct.includes('wordprocessingml')) {
      throw new Error('报告生成失败，请检查报告模板是否存在')
    }
    const blob = await res.blob()
    const objectUrl = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = objectUrl
    a.download = `安全阀校验报告_${row.orderCode}.docx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(objectUrl), 2000)
    message.success(`已下载「${row.orderCode}」校验报告`)
    reportShow.value = false
    if (props.status === 'print') markPrintedSafe(row.id)
  } catch (e) {
    notifyError(message, e, '下载失败')
  } finally {
    docxLoading.value = false
  }
}

/** 下载校验记录 docx（record.php 填充模板生成，与校验报告下载同类） */
async function downloadRecordDocx() {
  const row = recordRow.value
  if (!row || recordLoading.value) return
  recordLoading.value = true
  try {
    const url = `${API_BASE}/record.php?code=${encodeURIComponent(row.orderCode)}${stParam(row)}`
    const res = await fetch(url)
    const ct = res.headers.get('content-type') || ''
    if (!res.ok || !ct.includes('wordprocessingml')) {
      throw new Error('校验记录生成失败，请检查记录模板是否存在')
    }
    const blob = await res.blob()
    const objectUrl = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = objectUrl
    a.download = `安全阀校验记录_${row.orderCode}.docx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(objectUrl), 2000)
    message.success(`已下载「${row.orderCode}」校验记录`)
    recordShow.value = false
    if (props.status === 'print') markPrintedSafe(row.id)
  } catch (e) {
    notifyError(message, e, '下载失败')
  } finally {
    recordLoading.value = false
  }
}

/* ---------------- 批量工具栏 ---------------- */
/** 批量打印校验报告：逐份后端 PDF 合并打印（与下载 docx 同款模板样式） */
const batchPrintLoading = ref(false)

async function batchPrintReport() {
  const rows = list.value.filter((w) => checkedKeys.value.includes(w.id))
  if (!rows.length) {
    message.warning('请先勾选需要打印的工单')
    return
  }
  if (batchPrintLoading.value) return
  batchPrintLoading.value = true
  try {
    await printPdfUrls(
      rows.map((r) => `${API_BASE}/report.php?code=${encodeURIComponent(r.orderCode)}${stParam(r)}`),
      '批量校验报告'
    )
    if (props.status === 'print') markPrintedSafe(rows.map((r) => r.id))
  } catch (e) {
    notifyError(message, e, '批量打印失败')
  } finally {
    batchPrintLoading.value = false
  }
}

async function batchPrintRecord() {
  const rows = list.value.filter((w) => checkedKeys.value.includes(w.id))
  if (!rows.length) {
    message.warning('请先勾选需要打印的工单')
    return
  }
  if (batchPrintLoading.value) return
  batchPrintLoading.value = true
  try {
    await printPdfUrls(
      rows.map((r) => `${API_BASE}/record.php?code=${encodeURIComponent(r.orderCode)}${stParam(r)}&fmt=pdf`),
      '批量校验记录'
    )
    if (props.status === 'print') markPrintedSafe(rows.map((r) => r.id))
  } catch (e) {
    notifyError(message, e, '批量打印失败')
  } finally {
    batchPrintLoading.value = false
  }
}

/* ---------------- 打印台账：勾选工单 → 确认弹窗 → 下载模板填充后的 xlsx 到本地 ---------------- */
const ledgerLoading = ref(false)

function printLedger() {
  const rows = list.value.filter((w) => checkedKeys.value.includes(w.id))
  if (!rows.length) {
    message.warning('请先勾选需要打印台账的工单')
    return
  }
  // 与参考视频一致：点击后先弹确认框，确定才执行下载
  dialog.info({
    title: '信息',
    content: '确认要下载台账吗？',
    positiveText: '确定',
    negativeText: '取消',
    onPositiveClick: () => downloadLedger(rows)
  })
}

async function downloadLedger(rows) {
  if (ledgerLoading.value) return
  ledgerLoading.value = true
  try {
    const res = await fetch(`${API_BASE}/ledger.php?ids=${rows.map((r) => r.id).join(',')}${stParam(rows[0])}`)
    const ct = res.headers.get('content-type') || ''
    if (!res.ok || !ct.includes('spreadsheetml')) {
      throw new Error('台账生成失败，请检查模板管理中的台账模板')
    }
    const blob = await res.blob()
    const objectUrl = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = objectUrl
    // 文件名与参考视频一致：台账 + 年月日（如 台账261201.xlsx）
    const d = new Date()
    const ymd = String(d.getFullYear()).slice(-2) + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0')
    a.download = `台账${ymd}.xlsx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(objectUrl), 2000)
    message.success('成功')
  } catch (e) {
    notifyError(message, e, '台账下载失败')
  } finally {
    ledgerLoading.value = false
  }
}

// 打标导出：内容与 C 端一键打标（PreviewModal.buildMarkCsvLine）完全一致，
// 按「一键打标.orzx」模板内嵌样例的 26 段逗号格式生成（模板按段号分发）：
//   seg1/22=产品编号 seg2/3/4=整定压力(值/整数位/小数两位) seg5~10=辅助段(按样例补 0)
//   seg11~15=校验年个位/2位/4位/月/日 seg16~20=下次校验同构 seg21=分隔符
//   seg23=报告二维码URL seg24=校验编号 seg25=空 seg26=公称通径
const pad2n = (n) => String(n).padStart(2, '0')
const markDateParts = (d) => [
  String(d.getFullYear() % 10),
  String(d.getFullYear() % 100),
  String(d.getFullYear()),
  pad2n(d.getMonth() + 1),
  pad2n(d.getDate())
]
// 下次校验日期 = 校验日期 + 周期年 − 1 天（与报告/铭牌口径一致）
const markNextDate = (w) => {
  const base = w.inspectorTime ? new Date(String(w.inspectorTime).replace(/-/g, '/')) : null
  if (!base || Number.isNaN(base.getTime())) return null
  const d = new Date(base)
  d.setFullYear(d.getFullYear() + Math.max(1, Number(w.periodYears) || 1))
  d.setDate(d.getDate() - 1)
  return d
}
const buildMarkLine = (w) => {
  const chk = w.inspectorTime ? new Date(String(w.inspectorTime).replace(/-/g, '/')) : null
  const ok = (d) => d && !Number.isNaN(d.getTime())
  const dP = ok(chk) ? markDateParts(chk) : ['', '', '', '', '']
  const nP = ok(markNextDate(w)) ? markDateParts(markNextDate(w)) : ['', '', '', '', '']
  const sp = Number(w.setPress) || 0
  const manuNo = w.manuNo || ''
  const reportUrl = `${API_BASE}/report.php?code=${encodeURIComponent(w.orderCode)}${stParam(w)}`
  return [
    manuNo,                              // 1 产品编号
    sp.toFixed(2),                       // 2 整定压力
    String(Math.floor(sp)),              // 3 压力整数位
    sp.toFixed(2).split('.')[1] || '00', // 4 压力小数两位
    sp.toFixed(2),                       // 5 辅助字段（样例同压力）
    '0',                                 // 6 辅助字段（未被引用）
    '0',                                 // 7 辅助字段（样例 -16）
    '0',                                 // 8 辅助字段（样例 0.76）
    '0',                                 // 9 辅助字段（未被引用）
    '0',                                 // 10 辅助字段（样例 -24）
    dP[0], dP[1], dP[2], dP[3], dP[4],   // 11-15 校验日期拆位
    nP[0], nP[1], nP[2], nP[3], nP[4],   // 16-20 下次校验日期拆位
    '/',                                 // 21 分隔符（样例固定）
    manuNo,                              // 22 产品编号（样例与段1相同）
    reportUrl,                           // 23 报告二维码地址
    w.orderCode || '',                   // 24 校验编号
    '',                                  // 25 空（样例为空）
    w.diameterNominal ?? ''              // 26 公称通径
  ].join(',')
}

function exportMark() {
  const rows = list.value.filter((w) => checkedKeys.value.includes(w.id))
  if (!rows.length) {
    message.warning('请先勾选需要导出的工单')
    return
  }
  const content = rows.map(buildMarkLine).join('\r\n') + '\r\n'
  downloadTxt(`打标记录-${Date.now()}.txt`, content)
  message.success(`已导出 ${rows.length} 条打标记录（与 C 端打标数据同格式）`)
}

function rowProps(row) {
  return { style: 'cursor:pointer' }
}
</script>

<template>
  <div class="page-card">
    <!-- 筛选区 -->
    <n-form size="small" :show-feedback="false" label-placement="left" class="search-form">
      <n-grid :cols="24" :x-gap="12" :y-gap="12">
        <n-form-item-gi v-if="showSite" :span="8" label="站点">
          <n-select
            v-model:value="filters.siteId"
            placeholder="全部站点"
            clearable
            filterable
            :options="siteOptions"
            @update:value="doSearch"
          />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="委托单号">
          <n-input v-model:value="filters.code" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="检验编号">
          <n-input v-model:value="filters.orderCode" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="使用单位">
          <n-input v-model:value="filters.custName" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="出厂编号">
          <n-input v-model:value="filters.manuNo" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="10" label="委托日期">
          <n-date-picker v-model:value="filters.dateRange" type="daterange" clearable style="width: 100%" />
        </n-form-item-gi>
        <n-gi :span="6" class="search-btns">
          <n-button type="primary" size="small" @click="doSearch">
            <template #icon><n-icon><SearchIcon /></n-icon></template>
            查询
          </n-button>
          <n-button size="small" @click="resetSearch">
            <template #icon><n-icon><RefreshIcon /></n-icon></template>
            重置
          </n-button>
        </n-gi>
      </n-grid>
    </n-form>

    <n-space justify="space-between">

      
    <!-- 校验退回 -->
    <div v-if="status === 'rejected'" class="toolbar">
      <span style="width:10px"></span>
    </div>
    
    <!-- 检验中批量提交结果工具栏 -->
    <div v-if="status === 'inspection'" class="toolbar inline">
      <n-button
        size="small"
        type="success"
        ghost
        v-perm="'workorder:inspection:result'"
        @click="openBatchSubmitResult"
      >批量提交结果</n-button>
    </div>

    <!-- 待检验批量提交工具栏 -->
    <div v-if="status === 'wait'" class="toolbar inline">
      <n-button
        size="small"
        type="warning"
        :loading="batchSubmitLoading"
        v-perm="'workorder:wait:submit'"
        @click="batchSubmit"
      >批量提交</n-button>
    </div>

    <!-- 审核 / 审批批量工具栏 -->
    <div v-if="status === 'audit' || status === 'approval'" class="toolbar">
      <n-space>
        <n-button
          size="small"
          type="primary"
          :loading="gateLoading"
          v-perm="gatePerms().pass"
          @click="batchGate(true)"
        >批量{{ passLabel }}</n-button>
        <n-button size="small" type="error" secondary v-perm="gatePerms().reject" @click="batchGate(false)">批量退回</n-button>
      </n-space>
    </div>

    <!-- 批量工具栏 -->
    <div v-if="batchPrint" class="toolbar">
      <n-space>
        <n-button size="small" type="primary" :loading="batchPrintLoading" v-perm="printPerm()" @click="batchPrintReport">批量打印校验报告</n-button>
        <n-button size="small" type="primary" :loading="batchPrintLoading" v-perm="printPerm()" @click="batchPrintRecord">批量打印校验记录</n-button>
        <n-button size="small" :loading="ledgerLoading" v-perm="printPerm()" @click="printLedger">打印台账</n-button>
        <n-button size="small" v-perm="exportPerm()" @click="exportMark">导出打标记录-txt</n-button>
      </n-space>
    </div>

    <!-- 可选项：紧贴表格上方右侧，勾选显示隐藏列；左侧为已选条数 -->
    <div class="table-filter-bar">
      <span class="selected-tip">已选 <span class="sel-count">{{ checkedKeys.length }}</span> 条</span>
      <n-popselect v-model:value="visibleExtra" multiple :options="extraCols" trigger="click" scrollable>
        <n-button size="small" title="可选项" class="filter-icon-btn">
          <template #icon><n-icon :component="FilterOutline" /></template>
        </n-button>
      </n-popselect>
    </div>
    </n-space>

    <n-data-table
      v-model:checked-row-keys="checkedKeys"
      remote
      :columns="columns"
      :data="list"
      :loading="store.loading.workorders"
      :row-key="(r) => r.id"
      :row-props="rowProps"
      :scroll-x="scrollX"
      :pagination="pagination"
      @update:sorter="handleSorter"
      size="small"
    />

    <WorkorderDetail v-model:show="detailShow" :row="detailRow" />
    <SubmitResultModal v-model:show="submitShow" :row="submitRow" />
    <BatchSubmitResultModal v-model:show="batchResultShow" :rows="list.filter((w) => checkedKeys.includes(w.id))" />

    <!-- 校验报告：打印 / 下载 docx -->
    <n-modal v-model:show="reportShow" preset="card" title="信息" style="width: 380px">
      <div class="report-confirm">
        <p class="report-confirm-text">确认要打印吗？</p>
        <p class="report-confirm-sub" v-if="reportRow">
          校验编号：{{ reportRow.orderCode }}
        </p>
      </div>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button type="primary" :disabled="docxLoading" @click="confirmPrintReport">打印</n-button>
          <n-button :loading="docxLoading" @click="downloadReportDocx">下载</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 校验记录：打印 / 下载 docx（与校验报告同款确认弹窗） -->
    <n-modal v-model:show="recordShow" preset="card" title="信息" style="width: 380px">
      <div class="report-confirm">
        <p class="report-confirm-text">确认要打印吗？</p>
        <p class="report-confirm-sub" v-if="recordRow">
          校验编号：{{ recordRow.orderCode }}
        </p>
      </div>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button type="primary" :disabled="recordLoading" @click="confirmPrintRecord">打印</n-button>
          <n-button :loading="recordLoading" @click="downloadRecordDocx">下载</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 退回原因 -->
    <n-modal v-model:show="rejectShow" preset="card" :title="status === 'approval' ? '审批退回' : '审核退回'" style="width: 460px">
      <n-input
        v-model:value="rejectReason"
        type="textarea"
        placeholder="请填写退回原因（必填）"
        :autosize="{ minRows: 3, maxRows: 6 }"
      />
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button @click="rejectShow = false">取消</n-button>
          <n-button type="error" :loading="gateLoading" @click="confirmReject">确认退回</n-button>
        </div>
      </template>
    </n-modal>
  </div>
</template>

<style lang="scss" scoped>
.search-form {
  padding-bottom: 4px;
  border-bottom: 1px dashed #e5e5e5;
  margin-bottom: 4px;
}

.search-btns {
  display: flex;
  gap: 10px;
}

/* 紧贴表格上方的可选项图标按钮 + 已选条数 */
.table-filter-bar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  margin-bottom: 6px;

  .selected-tip {
    font-size: 13px;
    color: $text-secondary;

    .sel-count {
      color: #2b6de8;
      padding: 0 2px;
    }
  }
}

.filter-icon-btn {
  width: 28px;
  min-width: 28px;
  padding: 0 !important;

  :deep(.n-button__content) {
    display: flex;
    justify-content: center;
    width: 100%;
  }
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;

  &.inline {
    justify-content: flex-start;
    gap: 12px;
  }
}

/* 校验报告确认弹窗 */
.report-confirm {
  padding: 6px 0 2px;

  .report-confirm-text {
    font-size: 14px;
    color: #333;
  }

  .report-confirm-sub {
    margin-top: 6px;
    font-size: 12px;
    color: #999;
  }
}
</style>
