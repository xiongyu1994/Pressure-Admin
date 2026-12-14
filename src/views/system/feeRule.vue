<script setup>
import { notifyError } from '@/utils/apiError'
import { ref, reactive, computed, h, onMounted } from 'vue'
import { useMessage } from 'naive-ui'
import { NButton, NSwitch, NSpace, NPopconfirm } from 'naive-ui'
import request from '@/utils/request'
import { hasPerm } from '@/utils/permission'
import { useUserStore } from '@/store/user'

const message = useMessage()
const userStore = useUserStore()
const isSuperAdmin = () => (userStore.permissions || []).includes('*')

/* 站点选项（超管可筛选/指定，普通账号锁定本站点） */
const siteOptions = ref([])
async function loadSiteOptions() {
  try {
    const data = await request.get('/system/site/list', { page: 1, limit: 200 })
    siteOptions.value = (data.list || []).map((s) => ({ label: s.name, value: s.id }))
  } catch {}
}

/* ---------------- 接口类型 ---------------- */
const PORT_OPTIONS = [
  { label: '未知', value: '未知' },
  { label: '丝口', value: '丝口' },
  { label: '法兰', value: '法兰' }
]

/* ---------------- 列表 ---------------- */
const loading = ref(false)
const list = ref([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const filter = reactive({ siteId: null, portType: null })

async function load() {
  loading.value = true
  try {
    const params = { page: page.value, limit: pageSize.value }
    if (filter.siteId) params.siteId = filter.siteId
    if (filter.portType) params.portType = filter.portType
    const data = await request.get('/system/feeRule/list', params)
    list.value = data.list || []
    total.value = data.total || 0
  } catch (e) {
    notifyError(message, e, '加载收费标准失败')
  } finally {
    loading.value = false
  }
}

/** 启用中的规则（测试工具计算用） */
const activeRules = computed(() => list.value.filter((r) => r.status))

function handlePageChange(p) {
  page.value = p
  load()
}

function handlePageSizeChange(s) {
  pageSize.value = s
  page.value = 1
  load()
}

/* ---------------- 测试工具 ---------------- */
const calc = reactive({ portType: '未知', press: null, setting: null, dia: null })
const calcAmount = ref(null)

const fmtNum = (v) => {
  const n = Number(v)
  return Number.isInteger(n) ? String(n) : String(parseFloat(n.toFixed(3)))
}

/** 公式求值：纯数字=固定费用；DN*N=公称直径×N */
function evalFormula(formula, dia) {
  const f = String(formula).toUpperCase()
  if (/^\d+(\.\d+)?$/.test(f)) return parseFloat(f)
  const m = f.match(/^DN\*(\d+(\.\d+)?)$/)
  if (m) {
    if (calc.dia === null || calc.dia === '') return null // DN 系数需要公称直径
    return parseFloat(dia) * parseFloat(m[1])
  }
  return null
}

function doCalc() {
  if (calc.press === null && calc.setting === null && calc.dia === null) {
    message.warning('请先输入公称压力 / 整定压力 / 公称直径')
    return
  }
  const inRange = (v, lo, hi) => {
    if (v === null || v === '') return false
    const n = parseFloat(v)
    return n >= parseFloat(lo) && n < parseFloat(hi)
  }
  const hit = activeRules.value.find(
    (r) =>
      r.portType === calc.portType &&
      inRange(calc.press, r.pressMin, r.pressMax) &&
      inRange(calc.setting, r.settingMin, r.settingMax) &&
      inRange(calc.dia, r.diaMin, r.diaMax)
  )
  if (!hit) {
    calcAmount.value = null
    message.warning('未找到匹配的收费规则')
    return
  }
  const amount = evalFormula(hit.formula, calc.dia)
  if (amount === null) {
    calcAmount.value = null
    message.warning(`公式「${hit.formula}」需要公称直径，请填写后重试`)
    return
  }
  calcAmount.value = Math.round(amount * 100) / 100
}

function resetCalc() {
  calc.portType = '未知'
  calc.press = null
  calc.setting = null
  calc.dia = null
  calcAmount.value = null
}

/* ---------------- 表格列 ---------------- */
const ruleText = (r) =>
  `${fmtNum(r.pressMin)}≤公称压力<${fmtNum(r.pressMax)}；${fmtNum(r.settingMin)}≤整定压力<${fmtNum(r.settingMax)}；${fmtNum(r.diaMin)}≤公称直径<${fmtNum(r.diaMax)}`

const columns = [
  {
    title: '操作',
    key: 'ops',
    width: 130,
    render(row) {
      const btns = []
      if (hasPerm('system:feeRule:edit')) {
        btns.push(
          h(NButton, { size: 'tiny', type: 'info', quaternary: true, onClick: () => openEdit(row) }, { default: () => '编辑' })
        )
      }
      if (hasPerm('system:feeRule:delete')) {
        btns.push(
          h(NPopconfirm, { onPositiveClick: () => removeRow(row) }, {
            trigger: () => h(NButton, { size: 'tiny', type: 'error', quaternary: true }, { default: () => '删除' }),
            default: () => '确定删除该收费标准吗？'
          })
        )
      }
      return h(NSpace, { size: 4 }, { default: () => btns })
    }
  },
  {
    title: '状态',
    key: 'status',
    width: 90,
    render(row) {
      return h(NSwitch, {
        value: row.status,
        size: 'medium',
        loading: row._statusLoading,
        disabled: !hasPerm('system:feeRule:status'),
        onUpdateValue: (v) => toggleStatus(row, v)
      })
    }
  },
  { title: '站点', key: 'siteName', width: 180, ellipsis: { tooltip: true } },
  { title: '接口类型', key: 'portType', width: 110, ellipsis: { tooltip: true } },
  { title: '规则', key: 'rule', minWidth: 340, ellipsis: { tooltip: true }, render: ruleText },
  { title: '费用计算公式', key: 'formula', width: 150, ellipsis: { tooltip: true } },
  { title: '收费文件编号', key: 'fileNo', width: 200, ellipsis: { tooltip: true } }
]

async function toggleStatus(row, v) {
  row._statusLoading = true
  try {
    await request.post('/system/feeRule/status', { id: row.id, status: v ? 1 : 0 })
    row.status = v
    message.success(`已${v ? '启用' : '停用'}`)
  } catch (e) {
    notifyError(message, e, '操作失败')
  } finally {
    row._statusLoading = false
  }
}

async function removeRow(row) {
  try {
    await request.post('/system/feeRule/delete', { id: row.id })
    message.success('已删除')
    await load()
  } catch (e) {
    notifyError(message, e, '删除失败')
  }
}

/* ---------------- 新增 / 编辑弹窗 ---------------- */
const showModal = ref(false)
const saving = ref(false)
const editingId = ref(null)
const form = reactive({
  siteId: null,
  portType: '未知',
  pressMin: null,
  pressMax: null,
  settingMin: null,
  settingMax: null,
  diaMin: null,
  diaMax: null,
  formula: '',
  fileNo: '',
  status: false
})

function openAdd() {
  editingId.value = null
  Object.assign(form, {
    siteId: isSuperAdmin() ? null : userStore.siteId,
    portType: '未知',
    pressMin: null,
    pressMax: null,
    settingMin: null,
    settingMax: null,
    diaMin: null,
    diaMax: null,
    formula: '',
    fileNo: '',
    status: false
  })
  showModal.value = true
}

function openEdit(row) {
  editingId.value = row.id
  Object.assign(form, {
    siteId: row.siteId,
    portType: row.portType,
    pressMin: row.pressMin,
    pressMax: row.pressMax,
    settingMin: row.settingMin,
    settingMax: row.settingMax,
    diaMin: row.diaMin,
    diaMax: row.diaMax,
    formula: row.formula,
    fileNo: row.fileNo,
    status: row.status
  })
  showModal.value = true
}

const FORMULA_RE = /^\s*(\d+(\.\d+)?|DN\*\d+(\.\d+)?)\s*$/i

async function save() {
  if (!form.siteId) {
    message.warning('请选择站点')
    return
  }
  if (!form.formula || !FORMULA_RE.test(form.formula)) {
    message.warning('费用计算公式支持数字或 DN*N 系数格式')
    return
  }
  if (!form.fileNo) {
    message.warning('请输入收费文件编号')
    return
  }
  saving.value = true
  try {
    const payload = {
      siteId: form.siteId,
      portType: form.portType,
      pressMin: form.pressMin,
      pressMax: form.pressMax,
      settingMin: form.settingMin,
      settingMax: form.settingMax,
      diaMin: form.diaMin,
      diaMax: form.diaMax,
      formula: String(form.formula).trim().toUpperCase(),
      fileNo: form.fileNo,
      status: form.status ? 1 : 0
    }
    if (editingId.value) {
      await request.post('/system/feeRule/update', { id: editingId.value, ...payload })
      message.success('修改成功')
    } else {
      await request.post('/system/feeRule/add', payload)
      message.success('新增收费标准成功')
    }
    showModal.value = false
    await load()
  } catch (e) {
    notifyError(message, e, '保存失败')
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  loadSiteOptions()
  load()
})
</script>

<template>
  <div class="fee-rule-page">
    <!-- 测试工具 -->
    <div class="page-card calc-card">
      <div class="calc-title">测试工具</div>
      <n-space :size="16" align="center" wrap>
        <n-space :size="6" align="center">
          <span class="calc-label">接口类型</span>
          <n-select v-model:value="calc.portType" :options="PORT_OPTIONS" style="width: 120px" size="small" />
        </n-space>
        <n-space :size="6" align="center">
          <span class="calc-label">公称压力</span>
          <n-input-number v-model:value="calc.press" placeholder="请输入" :min="0" :show-button="false" style="width: 120px" size="small" />
          <span class="calc-unit">MPa</span>
        </n-space>
        <n-space :size="6" align="center">
          <span class="calc-label">整定压力</span>
          <n-input-number v-model:value="calc.setting" placeholder="请输入" :min="0" :show-button="false" style="width: 120px" size="small" />
          <span class="calc-unit">MPa</span>
        </n-space>
        <n-space :size="6" align="center">
          <span class="calc-label">公称直径</span>
          <n-input-number v-model:value="calc.dia" placeholder="请输入" :min="0" :show-button="false" style="width: 120px" size="small" />
          <span class="calc-unit">mm</span>
        </n-space>
        <n-space :size="6" align="center">
          <span class="calc-label">金额</span>
          <span class="calc-amount">￥ {{ calcAmount === null ? 0 : calcAmount }}</span>
        </n-space>
        <n-space :size="8">
          <n-button type="primary" size="small" @click="doCalc">计算</n-button>
          <n-button size="small" @click="resetCalc">清空</n-button>
        </n-space>
      </n-space>
    </div>

    <!-- 列表 -->
    <div class="page-card">
      <div class="toolbar">
        <n-space :size="8" align="center">
          <span class="site-filter-label">站点</span>
          <n-select
            v-model:value="filter.siteId"
            placeholder="全部站点"
            clearable
            size="small"
            style="width: 200px"
            :options="siteOptions"
            :disabled="!isSuperAdmin()"
            @update:value="() => { page = 1; load() }"
          />
        </n-space>
        <n-button type="primary" size="small" v-perm="'system:feeRule:add'" @click="openAdd">新增</n-button>
      </div>

      <n-data-table
        remote
        size="small"
        :columns="columns"
        :data="list"
        :loading="loading"
        :row-key="(r) => r.id"
        :scroll-x="1100"
        max-height="480"
        :pagination="{
          page,
          itemCount: total,
          pageSize,
          showSizePicker: true,
          showQuickJumper: true,
          pageSizes: [15, 30, 50, 100, 200, 300, 500],
          onChange: handlePageChange,
          onUpdatePageSize: handlePageSizeChange,
          prefix: ({ itemCount }) => `共 ${itemCount} 条`
        }"
      />
    </div>

    <!-- 新增 / 编辑 -->
    <n-modal v-model:show="showModal" preset="card" :title="editingId ? '编辑' : '新增'" style="width: 640px">
      <n-form label-placement="left" label-width="110" size="small">
        <n-form-item label="站点" required>
          <n-select
            v-model:value="form.siteId"
            placeholder="请选择"
            :options="siteOptions"
            :disabled="!isSuperAdmin()"
          />
          <span v-if="!isSuperAdmin()" class="site-hint">仅可在本站点下新增规则</span>
        </n-form-item>
        <n-form-item label="接口类型" required>
          <n-select v-model:value="form.portType" :options="PORT_OPTIONS" />
        </n-form-item>
        <n-form-item label="公称压力" required>
          <div class="range-row">
            <n-input-number v-model:value="form.pressMin" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">MPa</span>
            <span class="range-mid">≤ 公称压力 &lt;</span>
            <n-input-number v-model:value="form.pressMax" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">MPa</span>
          </div>
        </n-form-item>
        <n-form-item label="整定压力" required>
          <div class="range-row">
            <n-input-number v-model:value="form.settingMin" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">MPa</span>
            <span class="range-mid">≤ 整定压力 &lt;</span>
            <n-input-number v-model:value="form.settingMax" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">MPa</span>
          </div>
        </n-form-item>
        <n-form-item label="公称直径" required>
          <div class="range-row">
            <n-input-number v-model:value="form.diaMin" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">mm</span>
            <span class="range-mid">≤ 公称直径 &lt;</span>
            <n-input-number v-model:value="form.diaMax" placeholder="请输入" :min="0" :show-button="false" class="range-input" />
            <span class="range-unit">mm</span>
          </div>
        </n-form-item>
        <n-form-item label="费用计算公式" required>
          <div style="width: 100%">
            <n-input v-model:value="form.formula" placeholder="请输入" />
            <div class="formula-tip">支持数字或DN*N系数格式</div>
          </div>
        </n-form-item>
        <n-form-item label="收费文件编号" required>
          <n-input v-model:value="form.fileNo" placeholder="请输入" />
        </n-form-item>
        <n-form-item label="状态">
          <n-switch v-model:value="form.status" size="medium" />
        </n-form-item>
      </n-form>
      <template #footer>
        <div style="display: flex; justify-content: center">
          <n-button type="primary" :loading="saving" @click="save">确认提交</n-button>
        </div>
      </template>
    </n-modal>
  </div>
</template>

<style lang="scss" scoped>
.fee-rule-page {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.calc-card {
  .calc-title {
    font-weight: 600;
    margin-bottom: 12px;
  }
  .calc-label {
    color: #666;
    font-size: 13px;
    white-space: nowrap;
  }
  .calc-unit {
    color: #999;
    font-size: 13px;
    white-space: nowrap;
  }
  .calc-amount {
    min-width: 80px;
    display: inline-block;
    background: #f5f6f8;
    border-radius: 4px;
    padding: 4px 12px;
    font-weight: 600;
    color: #333;
  }
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.range-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;

  .range-input {
    width: 150px;
  }
  .range-unit {
    color: #999;
    font-size: 13px;
    white-space: nowrap;
  }
  .range-mid {
    color: #333;
    font-size: 13px;
    white-space: nowrap;
  }
}

.formula-tip {
  color: #999;
  font-size: 12px;
  text-align: center;
  margin-top: 6px;
}

.site-filter-label {
  color: #666;
  font-size: 13px;
  white-space: nowrap;
}

.site-hint {
  color: #999;
  font-size: 12px;
}
</style>
