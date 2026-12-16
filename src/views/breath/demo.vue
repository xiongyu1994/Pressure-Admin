<script setup>
/**
 * 呼吸阀调校报告 —— Demo 提交表单
 * 字段根据后端 breath/fields 动态渲染（与模板 23 个 ${breath_xxx} 占位符一致），
 * 提交后生成 docx 并记录入库，可在列表中在线预览 / 下载 / 删除。
 * 普通账号固定本站点，超管可指定站点（提交与查询均按站点隔离）。
 */
import { notifyError } from '@/utils/apiError'
import { ref, reactive, computed, onMounted, h } from 'vue'
import { useMessage } from 'naive-ui'
import {
  NButton, NSpace, NTag, NInput, NInputNumber, NDatePicker, NSelect, NSpin
} from 'naive-ui'
import { Refresh as RefreshIcon, Search as SearchIcon } from '@vicons/ionicons5'
import request, { API_BASE } from '@/utils/request'
import { useUserStore } from '@/store/user'

const message = useMessage()
const userStore = useUserStore()
const isSuper = computed(() => userStore.roles && userStore.roles[0] === '超级管理员')

/* ---------------- 字段元数据（后端下发） ---------------- */
const fieldDefs = reactive({})   // key -> {key,label,hint,date,auto}
const groups = ref([])           // [{title, keys:[]}]
const autoDates = reactive({
  breath_calib_date: '', breath_next_calib_date: '',
  breath_inspector_date: '', breath_approver_date: '',
}) // 后端下发的自动日期（表单不展示，提交时以服务器日期为准）
const metaLoading = ref(true)

onMounted(() => {
  loadMeta()
  loadSites()
  loadList()
})

async function loadMeta() {
  metaLoading.value = true
  try {
    const data = await request.get('/breath/fields')
    Object.keys(fieldDefs).forEach((k) => delete fieldDefs[k])
    Object.assign(fieldDefs, data.fields || {})
    groups.value = data.groups || []
    Object.keys(autoDates).forEach((k) => { autoDates[k] = data.autoDates?.[k] || '' })
    // 用后端字段清单初始化表单（日期/数字必须 null，不能用空串，否则 NDatePicker/NInputNumber 报 Invalid value）
    initFormValues()
  } catch (e) {
    notifyError(message, e, '加载表单字段失败')
  } finally {
    metaLoading.value = false
  }
}

/* ---------------- 站点下拉（超管可选） ---------------- */
const siteOptions = ref([])
async function loadSites() {
  try {
    const data = await request.get('/system/site/list', { page: 1, limit: 200 })
    const rows = Array.isArray(data) ? data : (data.list || [])
    siteOptions.value = rows.map((s) => ({ label: s.name, value: s.id }))
  } catch (e) { /* 非超管无站点列表权限时忽略 */ }
}

/* ---------------- 表单 ---------------- */
const form = reactive({})
const saving = ref(false)

/** 数字字段正则（与模板 v-if 保持一致） */
const isNumberKey = (k) => /press|dn|leak_test/.test(k)

/** 按字段类型初始化表单值：日期/数字用 null（Naive UI 不接受空串），文本用 '' */
function initFormValues() {
  Object.keys(fieldDefs).forEach((k) => {
    if (!(k in form)) form[k] = (fieldDefs[k]?.date || isNumberKey(k)) ? null : ''
  })
}

/** 日期字段在前端存毫秒时间戳，提交时格式化为 YYYY-MM-DD */
function fmtDate(ms) {
  if (!ms) return ''
  const d = new Date(ms)
  const p = (n) => String(n).padStart(2, '0')
  return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
}

async function submit() {
  if (!form.breath_report_no) { message.warning('请填写报告编号'); return }
  if (!form.breath_cust_name) { message.warning('请填写使用单位'); return }
  saving.value = true
  try {
    const payload = {}
    Object.keys(fieldDefs).forEach((k) => {
      // 自动日期：用后端下发的当天/下次调校日期（后端提交时仍会再算一次并覆盖）
      if (fieldDefs[k]?.auto) payload[k] = autoDates[k] || ''
      else payload[k] = fieldDefs[k].date ? fmtDate(form[k]) : (form[k] ?? '')
    })
    if (isSuper.value && form.__siteId) payload.siteId = form.__siteId
    await request.post('/breath/submit', payload)
    message.success('提交成功，报告已生成，二维码见提交记录')
    resetForm()
    pagination.page = 1
    loadList()
  } catch (e) {
    notifyError(message, e, '提交失败')
  } finally {
    saving.value = false
  }
}

function resetForm() {
  const site = form.__siteId
  Object.keys(form).forEach((k) => delete form[k])
  initFormValues()
  if (isSuper.value) form.__siteId = site
}

/* ---------------- 记录列表 ---------------- */
const loading = ref(false)
const list = ref([])
const total = ref(0)
const filter = reactive({ keyword: '', siteId: null })
const pagination = reactive({
  page: 1,
  pageSize: 15,
  itemCount: 0,
  showSizePicker: true,
  pageSizes: [15, 30, 50, 100],
  prefix: ({ itemCount }) => `共 ${itemCount} 条`,
  onChange: (p) => { pagination.page = p; loadList() },
  onUpdatePageSize: (s) => { pagination.pageSize = s; pagination.page = 1; loadList() }
})

async function loadList() {
  loading.value = true
  try {
    const params = { page: pagination.page, limit: pagination.pageSize }
    if (filter.keyword) params.keyword = filter.keyword
    if (isSuper.value && filter.siteId) params.siteId = filter.siteId
    const data = await request.get('/breath/list', params)
    list.value = data.list || []
    total.value = data.total || 0
    pagination.itemCount = data.total || 0
  } catch (e) {
    notifyError(message, e, '加载提交记录失败')
  } finally {
    loading.value = false
  }
}
function search() { pagination.page = 1; loadList() }
function resetSearch() { filter.keyword = ''; filter.siteId = null; pagination.page = 1; loadList() }

/** 预览 / 下载 URL：拼接 API_BASE + 记录下发的站点令牌 st */
function reportUrl(row, fmt) {
  let url = API_BASE.replace(/\/+$/, '') + '/breath_report.php?id=' + row.id + '&st=' + encodeURIComponent(row.st)
  if (fmt) url += '&fmt=' + fmt
  return url
}
function preview(row) { window.open(reportUrl(row), '_blank') }

/** 二维码图片地址（纯 PNG，供 <img> 嵌入）：raw=1 强制二进制输出 */
function qrUrl(row) { return reportUrl(row) + '&qr=1&raw=1' }
/** 二维码放大页：带完整 favicon 与标题的展示页，浏览器直接打开 */
function qrPageUrl(row) { return reportUrl(row) + '&qr=1' }

async function remove(row) {
  try {
    await request.post('/breath/delete', { id: row.id })
    message.success('已删除')
    loadList()
  } catch (e) {
    notifyError(message, e, '删除失败')
  }
}

const columns = [
  { title: 'ID', key: 'id', width: 70 },
  { title: '报告编号', key: 'reportNo', width: 150, ellipsis: { tooltip: true } },
  { title: '使用单位', key: 'custName', ellipsis: { tooltip: true } },
  ...(isSuper.value ? [{ title: '站点', key: 'siteName', width: 160, ellipsis: { tooltip: true } }] : []),
  { title: '提交人', key: 'createBy', width: 110 },
  { title: '提交时间', key: 'createTime', width: 170, render: (row) => (row.createTime || '').slice(0, 10) },
  {
    title: '二维码', key: 'qrcode', align: 'center',
    render: (row) => h('img', {
      src: qrUrl(row),
      width: 68,
      height: 68,
      alt: '报告二维码',
      title: '扫码查看该报告，点击可放大',
      style: 'object-fit:contain;cursor:zoom-in;border:1px solid #e5e6eb;border-radius:4px;background:#fff',
      onClick: () => window.open(qrPageUrl(row), '_blank')
    })
  },
  {
    title: '报告', key: 'actions', width: 230, fixed: 'right',
    render: (row) => h(NSpace, { size: 8 }, () => [
      h(NButton, { size: 'small', type: 'primary', onClick: () => preview(row) }, { default: () => '预览' }),
      h(NButton, { size: 'small', onClick: () => window.open(reportUrl(row, 'docx'), '_blank') }, { default: () => '下载' }),
      h(NButton, { size: 'small', type: 'error', quaternary: true, onClick: () => remove(row) }, { default: () => '删除' }),
    ])
  },
]
</script>

<template>
  <div class="breath-demo">
    <!-- 提交记录 -->
    <div class="page-card">
      <div class="card-head"><h3>提交记录</h3><span class="sub">共 {{ total }} 条</span></div>
      <div class="toolbar">
        <n-input v-model:value="filter.keyword" placeholder="报告编号 / 使用单位" clearable style="width: 220px" @keyup.enter="search" />
        <n-select
          v-if="isSuper"
          v-model:value="filter.siteId"
          :options="siteOptions"
          placeholder="全部站点"
          clearable
          style="width: 180px"
        />
        <n-button type="primary" secondary @click="search"><template #icon><n-icon :component="SearchIcon" /></template>查询</n-button>
        <n-button @click="resetSearch"><template #icon><n-icon :component="RefreshIcon" /></template>重置</n-button>
      </div>
      <n-data-table
        :columns="columns"
        :data="list"
        :loading="loading"
        :bordered="false"
        :scroll-x="1100"
        :pagination="pagination"
      />
    </div>

    <!-- 提交表单 -->
    <div class="page-card" style="margin-top: 16px">
      <div class="card-head">
        <h3>呼吸阀调校报告 · 提交表单</h3>
        <span class="sub">按模板 23 个字段填写，提交后自动生成 Word 报告</span>
      </div>
      <n-spin :show="metaLoading">
        <div v-for="g in groups" :key="g.title" class="group">
          <div class="group-title">{{ g.title }}</div>
          <div class="grid">
            <div v-for="k in g.keys" :key="k" class="cell">
              <label class="field-label">
                {{ fieldDefs[k]?.label || k }}
                <span v-if="fieldDefs[k]?.auto" class="tag-auto">自动</span>
                <span v-else-if="fieldDefs[k]?.date" class="tag-date">日期</span>
              </label>
              <n-input
                v-if="fieldDefs[k]?.auto"
                :value="autoDates[k] || '提交时自动生成'"
                readonly
                style="width: 100%"
              />
              <n-date-picker
                v-else-if="fieldDefs[k]?.date"
                v-model:value="form[k]"
                type="date"
                format="yyyy-MM-dd"
                style="width: 100%"
                clearable
              />
              <n-input-number
                v-else-if="/press|dn|leak_test/.test(k)"
                v-model:value="form[k]"
                style="width: 100%"
                placeholder="数字"
              />
              <n-input
                v-else
                v-model:value="form[k]"
                :placeholder="fieldDefs[k]?.hint || '请输入'"
              />
            </div>
          </div>
        </div>
        <div v-if="isSuper" class="group">
          <div class="group-title">提交到站点</div>
          <div class="cell" style="max-width: 320px">
            <n-select v-model:value="form.__siteId" :options="siteOptions" placeholder="不选则默认第一个启用站点" clearable />
          </div>
        </div>
        <div class="submit-bar">
          <n-button @click="resetForm">重置</n-button>
          <n-button type="primary" :loading="saving" @click="submit">提交并生成报告</n-button>
        </div>
      </n-spin>
    </div>
  </div>
</template>

<style scoped lang="scss">
.breath-demo { padding: 4px; }
.card-head {
  display: flex; align-items: baseline; gap: 12px; margin-bottom: 16px;
  h3 { margin: 0; font-size: 16px; }
  .sub { color: #999; font-size: 13px; }
}
.group { margin-bottom: 18px; }
.group-title {
  font-size: 13px; font-weight: 600; color: #409eff;
  padding: 6px 10px; margin-bottom: 10px; background: #f0f7ff; border-left: 3px solid #409eff;
}
.grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px 18px; }
.cell { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.field-label { font-size: 13px; color: #555; }
.tag-date {
  font-size: 11px; color: #409eff; background: #ecf5ff;
  border-radius: 3px; padding: 0 5px; margin-left: 4px;
}
.tag-auto {
  font-size: 11px; color: #18a058; background: #e8f8ef;
  border-radius: 3px; padding: 0 5px; margin-left: 4px;
}
.submit-bar { display: flex; justify-content: flex-end; gap: 12px; border-top: 1px solid #eee; padding-top: 16px; }
.toolbar { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
@media (max-width: 1100px) { .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
