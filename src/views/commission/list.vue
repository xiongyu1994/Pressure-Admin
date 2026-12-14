<script setup>
import { Search as SearchIcon, Refresh as RefreshIcon } from '@vicons/ionicons5'
import { ref, reactive, computed, h, onMounted, onBeforeUnmount, watch } from 'vue'
import { useRouter } from 'vue-router'
import { NProgress, useMessage } from 'naive-ui'
import { NButton, NSpace, NTag, NPopconfirm } from 'naive-ui'
import QRCode from 'qrcode'
import { useBusinessStore, COMMISSION_STATUS, COMMISSION_STATUS_OPTIONS } from '@/store/business'
import { hasPerm } from '@/utils/permission'
import { notifyQueryError, notifyError } from '@/utils/apiError'
import { printPdfUrl } from '@/utils/print'
import { API_BASE } from '@/utils/request'
import CommissionDetail from '@/components/commission/CommissionDetail.vue'
import CommissionAdd from './add.vue'

const router = useRouter()
const message = useMessage()
const store = useBusinessStore()

/** 委托单公开入口的站点令牌参数（后端随列表行下发，按委托单 id+site 签发） */
const stParam = (row) => (row?.st ? `&st=${encodeURIComponent(row.st)}` : '')

/* 进入本页只查本页需要的接口：委托单列表 + 使用单位下拉 */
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
  () => store.commissionTotal,
  (v) => {
    pagination.itemCount = v
  }
)

/** 表格勾选（批量删除）：行 key 为委托单 id，翻页/查询后清空避免误删 */
const checkedRowKeys = ref([])

/** 时间戳 → YYYY-MM-DD（本地时区） */
function fmtDay(ts) {
  const d = new Date(ts)
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${d.getFullYear()}-${m}-${day}`
}

/** 筛选条件转接口参数（服务端过滤） */
function queryParams() {
  const p = { page: pagination.page, limit: pagination.pageSize }
  if (filters.code) p.code = filters.code
  if (filters.custId) p.custId = filters.custId
  if (filters.contact) p.contact = filters.contact
  if (filters.status) p.status = filters.status
  if (filters.dateRange && filters.dateRange.length === 2) {
    p.dateStart = fmtDay(filters.dateRange[0])
    p.dateEnd = fmtDay(filters.dateRange[1])
  }
  return p
}

/* 搜索区下方提示：编号已用至上次的校验编号（如 202611123） */
const lastUsedCode = ref('')
function loadLastUsedCode() {
  store.fetchNextSerial().then((info) => {
    if (info.lastCode) lastUsedCode.value = info.lastCode
  }).catch(() => {})
}

async function doFetch() {
  let ok = false
  checkedRowKeys.value = []
  try {
    await store.fetchCommissions(queryParams())
    ok = true
  } catch (e) {
    notifyQueryError(message, e)
  }
  // 每次列表刷新（新增/查询/重置/分页/排序）同步刷新「编号已用至」提示
  loadLastUsedCode()
  return ok
}

onMounted(() => {
  pagination.page = 1
  doFetch().finally(() => {})
  store.fetchUnits().catch(() => {})
})

/* ---------------- 筛选 ---------------- */
const filters = reactive({
  code: '',
  custId: null,
  contact: '',
  status: null,
  dateRange: null
})

const statusOptions = [
  { label: '全部', value: null },
  ...COMMISSION_STATUS_OPTIONS
]

async function doSearch() {
  pagination.page = 1
  // 请求失败（后端未连接 / 接口 404）时不提示「查询完成」
  if (await doFetch()) message.success('查询完成')
}

async function resetSearch() {
  filters.code = ''
  filters.custId = null
  filters.contact = ''
  filters.status = null
  filters.dateRange = null
  pagination.page = 1
  await doFetch()
}

/** 本页内排序（服务端未提供排序参数，仅对当前页数据排序） */
const sortState = reactive({ key: '', order: '' })

function handleSorter(state) {
  if (!state || !state.order || state.order === false) {
    sortState.key = ''
    sortState.order = ''
  } else {
    sortState.key = state.columnKey
    sortState.order = state.order
  }
}

const list = computed(() => {
  const rows = [...store.commissions]
  if (sortState.key && sortState.order) {
    const dir = sortState.order === 'ascend' ? 1 : -1
    rows.sort((a, b) => {
      const av = a[sortState.key] ?? ''
      const bv = b[sortState.key] ?? ''
      return av > bv ? dir : av < bv ? -dir : 0
    })
  }
  return rows
})

/* ---------------- 表格 ---------------- */
const baseColumns = [
  {
    title: '操作',
    key: 'actions',
    fixed: 'left',
    width: 180,
    render(row) {
      const ops = []
      if (hasPerm('commission:list:edit')) {
        ops.push(
          h(
            NButton,
            { size: 'tiny', type: 'primary', quaternary: true, onClick: () => editRow(row) },
            { default: () => '编辑' }
          )
        )
      }
      if (hasPerm('commission:list:view')) {
        ops.push(
          h(
            NButton,
            { size: 'tiny', type: 'info', quaternary: true, onClick: () => viewRow(row) },
            { default: () => '查看' }
          )
        )
      }
      // 等待签名/等待预检：未签名显示「签名」按钮，签名完成后显示「预检」按钮
      if (row.status === 'sign' || row.status === 'pending') {
        // if (hasPerm('commission:list:approve')) {
        //   ops.push(
        //     h(
        //       NPopconfirm,
        //       { onPositiveClick: () => passRow(row) },
        //       {
        //         trigger: () =>
        //           h(NButton, { size: 'tiny', type: 'success', quaternary: true }, { default: () => '通过' }),
        //         default: () => `通过后将为委托单「${row.code}」生成检验工单，确定吗？`
        //       }
        //     )
        //   )
        // }
        // if (hasPerm('commission:list:reject')) {
        //   ops.push(
        //     h(
        //       NButton,
        //       { size: 'tiny', type: 'warning', quaternary: true, onClick: () => openReject(row) },
        //       { default: () => '退回' }
        //     )
        //   )
        // }
        // 手机签名：等待预检且未签名时显示；签名完成后隐藏，出现「预检」按钮
        if (!row.signed && hasPerm('commission:list:sign')) {
          ops.push(
            h(
              NButton,
              { size: 'tiny', type: 'primary', quaternary: true, onClick: () => openSign(row) },
              { default: () => '签名' }
            )
          )
        }
        if (row.signed && hasPerm('commission:list:precheck')) {
          ops.push(
            h(
              NButton,
              { size: 'tiny', type: 'success', quaternary: true, onClick: () => openPrecheck(row) },
              { default: () => '预检' }
            )
          )
        }
        // if (hasPerm('commission:list:pay')) {
        //   ops.push(
        //     h(
        //       NButton,
        //       { size: 'tiny', quaternary: true, onClick: () => payRow(row) },
        //       { default: () => (row.paid ? '已付费' : '付费') }
        //     )
        //   )
        // }
      }
      if (hasPerm('commission:list:delete')) {
        ops.push(
          h(
            NPopconfirm,
            { onPositiveClick: () => deleteRow(row) },
            {
              trigger: () =>
                h(NButton, { size: 'tiny', type: 'error', quaternary: true }, { default: () => '删除' }),
              default: () => `确定删除委托单「${row.code}」吗？`
            }
          )
        )
      }
      if (hasPerm('commission:list:print')) {
        ops.push(
          h(
            NButton,
            { size: 'tiny', type: 'primary', quaternary: true, onClick: () => printCommission(row) },
            { default: () => '打印委托单' }
          )
        )
      }
      return h(NSpace, { size: 4 }, { default: () => ops })
    }
  },
  {
    title: '委托单状态',
    key: 'status',
    width: 100,
    render(row) {
      const s = COMMISSION_STATUS[row.status]
      return h(NTag, { type: s.type, size: 'small', bordered: false }, { default: () => s.label })
    }
  },
  /**{
    title: '预检',
    key: 'precheck',
    width: 70,
    render(row) {
      return row.precheck
        ? h(NTag, { type: 'success', size: 'small', bordered: false }, { default: () => '已预检' })
        : h(NTag, { size: 'small', bordered: false }, { default: () => '未预检' })
    }
  },**/
  { title: '委托单号', key: 'code', width: 150, sorter: 'default', ellipsis: { tooltip: true } },
  { title: '使用单位', key: 'custName', minWidth: 180, ellipsis: { tooltip: true } },
  { title: '单位联系人', key: 'client', width: 120, ellipsis: { tooltip: true } },
  { title: '检验单位', key: 'examName', width: 150, ellipsis: { tooltip: true } },
  {
    title: '校验编号',
    key: 'completedNum',
    width: 210,
    render(row) {
      return row.completedNum || '-'
    }
  },
  {
    title: '报告完成状态',
    key: 'reportDone',
    width: 110,
    render(row) {
      // 进度 = 已完成数量 / 当前阀门总数量；条上不显示百分比，下方展示 已完成/总数
      const done = row.reportDone || 0
      const total = row.valveCount || 0
      const pct = total ? Math.round((done / total) * 100) : 0
      return h('div', { class: 'progress-cell' }, [
        h(NProgress, {
          type: 'line',
          percentage: pct,
          showIndicator: false,
          color: '#26448f',
          railColor: '#e5e8ef'
        }),
        h('span', { class: 'progress-text' }, `${done}/${total}`)
      ])
    }
  },
]

/* ---------------- 列宽拖拽伸缩 ---------------- */
/** 各列当前宽度（拖动表头右边缘实时调整） */
const colWidths = reactive({
  actions: 250,
  status: 100,
  precheck: 70,
  code: 150,
  custName: 180,
  client: 120,
  examName: 150,
  completedNum: 210,
  reportDone: 110,
  createTime: 150
})

/** 表格总宽 = 各列宽之和，拖宽某列时表格同步加宽 */
const tableScrollX = computed(() =>
  Object.values(colWidths).reduce((a, b) => a + b, 0) + (hasPerm('commission:list:delete') ? 44 : 0)
)

/** 鼠标按下拖拽条：按横向位移实时改列宽（最小 60px） */
function startResize(e, key) {
  e.preventDefault()
  e.stopPropagation()
  const th = e.target.closest('th')
  const startX = e.clientX
  const startW = th ? th.offsetWidth : colWidths[key] || 100
  const move = (ev) => {
    colWidths[key] = Math.max(60, Math.round(startW + ev.clientX - startX))
  }
  const up = () => {
    document.removeEventListener('mousemove', move)
    document.removeEventListener('mouseup', up)
    document.body.style.cursor = ''
    document.body.style.userSelect = ''
  }
  document.addEventListener('mousemove', move)
  document.addEventListener('mouseup', up)
  document.body.style.cursor = 'col-resize'
  document.body.style.userSelect = 'none'
}

/** 包一列表头：标题 + 右边缘拖拽条 */
function withResizer(col) {
  return {
    ...col,
    minWidth: undefined,
    width: colWidths[col.key],
    title: () =>
      h('div', { class: 'th-resize-wrap' }, [
        h('span', { class: 'th-resize-title' }, col.title),
        h('span', { class: 'th-resizer', onMousedown: (e) => startResize(e, col.key) })
      ])
  }
}

/** 有删除权限才显示勾选列；勾选列固定左侧且不参与列宽拖拽 */
const selectionColumns = [{ type: 'selection', fixed: 'left', width: 44 }]
const columns = computed(() => [
  ...(hasPerm('commission:list:delete') ? selectionColumns : []),
  ...baseColumns.map(withResizer)
])

/* ---------------- 行操作 ---------------- */
const detailShow = ref(false)
const detailRow = ref(null)
const detailMode = ref('view')

/* 弹窗新增（复用现场送检表单，提交成功后关闭弹窗并刷新列表） */
const addShow = ref(false)
function onAddSubmitted() {
  addShow.value = false
  pagination.page = 1
  doFetch().catch(() => {})
}

function viewRow(row) {
  detailRow.value = row
  detailMode.value = 'view'
  detailShow.value = true
}

function editRow(row) {
  detailRow.value = row
  detailMode.value = 'edit'
  detailShow.value = true
}

async function passRow(row) {
  try {
    await store.approveCommission(row.id)
    message.success(`委托单「${row.code}」审核通过，已生成检验工单`)
  } catch (e) {
    notifyError(message, e, '审核失败')
  }
}

async function deleteRow(row) {
  try {
    await store.removeCommission(row.id)
    message.success('删除成功')
  } catch (e) {
    notifyError(message, e, '删除失败')
  }
}

/** 批量删除：勾选行 → 一次请求软删除，完成后清空勾选 */
const batchDeleting = ref(false)
async function batchDelete() {
  const ids = checkedRowKeys.value.map((k) => Number(k)).filter(Boolean)
  if (!ids.length) {
    message.warning('请先勾选要删除的委托单')
    return
  }
  batchDeleting.value = true
  try {
    await store.batchRemoveCommissions(ids)
    checkedRowKeys.value = []
    message.success(`已删除 ${ids.length} 条委托单`)
  } catch (e) {
    notifyError(message, e, '批量删除失败')
  } finally {
    batchDeleting.value = false
  }
}

/* ---------------- 手机扫码签名 ---------------- */
const signShow = ref(false)
const signRow = ref(null)
const signUrl = ref('')
const qrData = ref('')
const signLoading = ref(false)
let signTimer = null

async function openSign(row) {
  signRow.value = row
  signUrl.value = ''
  qrData.value = ''
  signShow.value = true
  signLoading.value = true
  try {
    const data = await store.signQrcode(row.id)
    signUrl.value = data.url
    await refreshQr()
    // 手机完成签名后自动检测并关闭弹窗
    stopSignPoll()
    signTimer = setInterval(() => checkSign(false), 3000)
  } catch (e) {
    notifyError(message, e, '获取签名二维码失败')
    signShow.value = false
  } finally {
    signLoading.value = false
  }
}

/** 二维码内容可手改（如把 localhost 换成电脑局域网 IP），改完重新生成 */
async function refreshQr() {
  if (!signUrl.value) return
  try {
    qrData.value = await QRCode.toDataURL(signUrl.value, { width: 260, margin: 1 })
  } catch (e) {
    qrData.value = ''
  }
}

async function checkSign(manual) {
  if (!signRow.value) return
  try {
    const data = await store.signStatus(signRow.value.id)
    if (data.signed) {
      stopSignPoll()
      message.success(`委托单「${signRow.value.code}」已完成手机签名，可进行预检`)
      signShow.value = false
      store.fetchCommissions().catch(() => {})
    } else if (manual) {
      message.info('尚未收到手机签名，请在手机上完成签名提交')
    }
  } catch (e) {
    if (manual) notifyError(message, e, '查询签名状态失败')
  }
}

function stopSignPoll() {
  if (signTimer) {
    clearInterval(signTimer)
    signTimer = null
  }
}
watch(signShow, (v) => {
  if (!v) stopSignPoll()
})
onBeforeUnmount(stopSignPoll)

/* ---------------- 预检（录入开抽流水号） ---------------- */
const precheckShow = ref(false)
const precheckRowData = ref(null)
const serialNo = ref('')
const precheckLoading = ref(false)

function openPrecheck(row) {
  precheckRowData.value = row
  serialNo.value = ''
  precheckShow.value = true
  // 默认填充：全部历史已用最大流水号 + 1（全局连续，不随月份/年份重置）
  store
    .fetchNextSerial()
    .then((info) => {
      if (info.lastCode) lastUsedCode.value = info.lastCode
      if (info.next && precheckShow.value) serialNo.value = String(info.next)
    })
    .catch(() => {})
}

async function confirmPrecheck() {
  const row = precheckRowData.value
  const serial = serialNo.value.trim()
  if (!serial) {
    message.warning('请输入开抽流水号')
    return
  }
  precheckLoading.value = true
  try {
    const res = await store.precheckCommission(row.id, serial)
    precheckShow.value = false
    const start = res?.checkCodeStart || ''
    const end = res?.checkCodeEnd || ''
    const codeText = start && start !== end ? `${start} - ${end}` : start || ''
    message.success(`委托单「${row.code}」预检通过，已进入待检验${codeText ? `，校验编号 ${codeText}` : ''}`)
    // 预检生成了新校验编号，立即刷新「编号已用至」提示
    loadLastUsedCode()
  } catch (e) {
    // 流水号重复 / 未完成签名等后端校验失败在此提示
    notifyError(message, e, '提交失败')
  } finally {
    precheckLoading.value = false
  }
}

async function payRow(row) {
  try {
    await store.setPaid(row.id)
    message.success(`委托单「${row.code}」已登记付费`)
  } catch (e) {
    notifyError(message, e, '操作失败')
  }
}

/* ---------------- 打印委托单：确认弹窗（打印走模板 PDF，下载填充后的 xlsx） ---------------- */
const printShow = ref(false)
const printRow = ref(null)
const printLoading = ref(false)

function printCommission(row) {
  printRow.value = row
  printShow.value = true
}

/** 打印：后端用模板管理里的委托单模板填充后转 PDF，调起打印 */
async function confirmPrintCommission() {
  const row = printRow.value
  if (!row || printLoading.value) return
  printLoading.value = true
  try {
    await printPdfUrl(`${API_BASE}/commission_docx.php?id=${row.id}${stParam(row)}&fmt=pdf`, `安全阀校验委托单_${row.code}`)
    printShow.value = false
  } catch (e) {
    notifyError(message, e, '打印失败')
  } finally {
    printLoading.value = false
  }
}

/** 下载：模板管理里的委托单模板填充字段后导出 xlsx */
async function downloadCommissionXlsx() {
  const row = printRow.value
  if (!row || printLoading.value) return
  printLoading.value = true
  try {
    const url = `${API_BASE}/commission_docx.php?id=${row.id}${stParam(row)}`
    const res = await fetch(url)
    const ct = res.headers.get('content-type') || ''
    if (!res.ok || !ct.includes('spreadsheetml')) {
      throw new Error('委托单生成失败，请检查模板管理中的委托单模板')
    }
    const blob = await res.blob()
    const objectUrl = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = objectUrl
    a.download = `安全阀校验委托单_${row.code}.xlsx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(objectUrl), 2000)
    message.success(`已下载「${row.code}」委托单`)
    printShow.value = false
  } catch (e) {
    notifyError(message, e, '下载失败')
  } finally {
    printLoading.value = false
  }
}

/* ---------------- 退回弹窗 ---------------- */
const rejectShow = ref(false)
const rejectRow = ref(null)
const rejectReason = ref('')

function openReject(row) {
  rejectRow.value = row
  rejectReason.value = ''
  rejectShow.value = true
}

async function confirmReject() {
  if (!rejectReason.value.trim()) {
    message.warning('请填写退回原因')
    return
  }
  try {
    await store.rejectCommission(rejectRow.value.id, rejectReason.value.trim())
    rejectShow.value = false
    message.success('已退回')
  } catch (e) {
    notifyError(message, e, '退回失败')
  }
}

const unitOptions = computed(() => store.units.map((u) => ({ label: u.name, value: u.id })))

</script>

<template>
  <div class="page-card">
    <n-form size="small" label-placement="left" :show-feedback="false" class="search-form">
      <n-grid :cols="24" :x-gap="12" :y-gap="12">
        <n-form-item-gi :span="8" label="申请单号">
          <n-input v-model:value="filters.code" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="使用单位">
          <n-select v-model:value="filters.custId" :options="unitOptions" filterable clearable placeholder="全部" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="委托人">
          <n-input v-model:value="filters.contact" placeholder="请输入" clearable @keyup.enter="doSearch" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="状态">
          <n-select v-model:value="filters.status" :options="statusOptions" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="委托日期">
          <n-date-picker v-model:value="filters.dateRange" type="daterange" clearable style="width: 100%" />
        </n-form-item-gi>
        <n-gi :span="8" class="search-btns">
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

    

    <div class="toolbar">
      <n-space align="center">
        <n-button size="small" type="primary" v-perm="'commission:list:add'" @click="addShow = true">新增</n-button>
        <n-popconfirm
          :disabled="!checkedRowKeys.length"
          :positive-button-props="{ type: 'error' }"
          @positive-click="batchDelete"
        >
          <template #trigger>
            <n-button
              size="small"
              type="error"
              ghost
              :disabled="!checkedRowKeys.length"
              :loading="batchDeleting"
              v-perm="'commission:list:delete'"
            >
              批量删除<span v-if="checkedRowKeys.length">（{{ checkedRowKeys.length }}）</span>
            </n-button>
          </template>
          确定删除选中的 {{ checkedRowKeys.length }} 条委托单吗？关联的检验工单也会一并删除。
        </n-popconfirm>
        <div v-if="lastUsedCode" class="serial-hint">编号已用至 <span>{{ lastUsedCode }}</span></div>
      </n-space>
    </div>

    <n-data-table
      remote
      :columns="columns"
      :data="list"
      :loading="store.loading.commissions"
      :row-key="(r) => r.id"
      v-model:checked-row-keys="checkedRowKeys"
      :scroll-x="tableScrollX"
      :pagination="pagination"
      @update:sorter="handleSorter"
      size="small"
    />

    <CommissionDetail v-model:show="detailShow" :row="detailRow" :mode="detailMode" />

    <!-- 新增委托单（复用现场送检表单） -->
    <n-modal
      v-model:show="addShow"
      preset="card"
      title="新增委托单"
      style="width: 1180px; max-width: 96vw"
      :bordered="false"
      :mask-closable="false"
    >
      <CommissionAdd v-if="addShow" modal @submitted="onAddSubmitted" />
    </n-modal>

    <!-- 打印委托单：确认弹窗（与校验记录同款） -->
    <n-modal v-model:show="printShow" preset="card" title="信息" style="width: 380px">
      <div class="print-confirm">
        <p class="print-confirm-text">确认打印委托单吗?</p>
        <p class="print-confirm-sub" v-if="printRow">委托单号：{{ printRow.code }}</p>
      </div>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button type="primary" :disabled="printLoading" @click="confirmPrintCommission">打印</n-button>
          <n-button :loading="printLoading" @click="downloadCommissionXlsx">下载</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 退回 -->
    <n-modal v-model:show="rejectShow" preset="card" title="退回委托单" style="width: 440px">
      <n-input v-model:value="rejectReason" type="textarea" placeholder="请填写退回原因" :rows="3" />
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button @click="rejectShow = false">取消</n-button>
          <n-button type="error" @click="confirmReject">确认退回</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 手机扫码签名 -->
    <n-modal v-model:show="signShow" preset="card" title="手机扫码签名" style="width: 420px">
      <n-spin :show="signLoading">
        <div class="sign-body">
          <div class="sign-tip">
            委托单：<b>{{ signRow?.code }}</b>
            <span v-if="signRow?.custName">（{{ signRow.custName }}）</span>
          </div>
          <div class="qr-wrap">
            <img v-if="qrData" :src="qrData" alt="签名二维码" class="qr-img" />
            <n-empty v-else description="二维码生成中…" style="padding: 40px 0" />
          </div>
          <div class="sign-tip">二维码地址（手机无法访问时可把 localhost 改成电脑局域网 IP，改完自动重新生成）</div>
          <n-input v-model:value="signUrl" size="small" @update:value="refreshQr" />
          <div class="sign-tip sign-hint">
            请使用手机微信「扫一扫」扫描二维码，在手机上完成手写签名并提交；签名完成后本弹窗自动关闭，
            操作栏的「签名」按钮将变为「预检」。
          </div>
        </div>
      </n-spin>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button @click="signShow = false">关闭</n-button>
          <n-button type="primary" @click="checkSign(true)">刷新签名状态</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 预检：录入开抽流水号 -->
    <n-modal v-model:show="precheckShow" preset="dialog" type="info" :show-icon="false"
      title="确认通过预检吗？请输入开抽流水号" style="width: 380px">
      <n-input v-model:value="serialNo" placeholder="请输入开抽流水号" @keyup.enter="confirmPrecheck" />
      <template #action>
        <n-space>
          <n-button @click="precheckShow = false">取消</n-button>
          <n-button type="primary" :loading="precheckLoading" @click="confirmPrecheck">确定</n-button>
        </n-space>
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

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 10px 0;
}

.serial-hint {
  font-size: 14px;
  span {
    margin:0 4px;
    font-size: 16px;
    color: #1E9FFF;
  }
}

/* 打印委托单确认弹窗 */
.print-confirm {
  .print-confirm-text {
    margin: 4px 0 6px;
    font-size: 14px;
    color: #333;
  }

  .print-confirm-sub {
    margin: 0;
    font-size: 12px;
    color: #999;
  }
}

.sign-body {
  display: flex;
  flex-direction: column;
  gap: 10px;

  .qr-wrap {
    display: flex;
    justify-content: center;
    padding: 6px 0;

    .qr-img {
      width: 240px;
      height: 240px;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
    }
  }

  .sign-tip {
    font-size: 12px;
    color: #888;
    line-height: 1.6;

    b {
      color: #333;
    }
  }

  .sign-hint {
    color: #b0b3ba;
  }
}

.progress-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-right: 8px;

  .progress-text {
    font-size: 12px;
    color: #666;
    line-height: 16px;
  }
}

/* 列宽拖拽：表头右边缘悬停出现蓝色竖条，按住左右拖动伸缩列宽 */
:deep(.n-data-table-th) {
  position: relative;
}

:deep(.th-resize-wrap) {
  display: flex;
  align-items: center;
  width: 100%;

  .th-resize-title {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .th-resizer {
    position: absolute;
    top: 0;
    bottom: 0;
    right: -2px;
    width: 8px;
    cursor: col-resize;
    z-index: 5;

    &::after {
      content: '';
      position: absolute;
      right: 3px;
      top: 20%;
      bottom: 20%;
      width: 2px;
      background: transparent;
      border-radius: 1px;
    }

    &:hover::after {
      background: #2b6de8;
    }
  }
}
</style>
