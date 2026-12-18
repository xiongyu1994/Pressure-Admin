<script setup>
import { notifyError } from '@/utils/apiError'
import { WORKING_MEDIA_OPTIONS } from '@/utils/options'
import { ref, reactive, computed, onMounted } from 'vue'
import { useMessage } from 'naive-ui'
import { useBusinessStore } from '@/store/business'

/**
 * 安全阀表单（弹窗 / 独立页面共用）
 * - 弹窗：由 ValveFormModal 包一层 n-modal，打开时调用 init(valve) 回填
 * - 页面：安全阀管理 → 新增安全阀（/valve/add）直接内嵌本表单
 */
const props = defineProps({
  /** 传入含 id 的阀门对象 = 编辑模式（隐藏提交数量）；不传/为空 = 新增模式 */
  valve: { type: Object, default: null },
  /** 提交按钮所需按钮级权限标识（v-perm），按使用场景由父组件传入 */
  submitPerm: { type: String, default: 'valve:add:save' }
})
const emit = defineEmits(['confirm'])

const message = useMessage()
const store = useBusinessStore()
const formRef = ref(null)
const submitting = ref(false)

const isEdit = computed(() => !!(props.valve && props.valve.id))

function emptyForm() {
  return {
    equipType: '安全阀',
    workingMedia: '蒸汽',
    setPress: null,
    workingPress: null,
    tagNo: '',
    idNo: '',
    designPress: null,
    workingTemp: '',
    protectedEquipType: '压力容器',
    vavleModel: '',
    manufacturer: '',
    vavleType: '弹簧全启式安全阀',
    diameterNominal: null,
    licenseNo: '',
    seatSize: null,
    pressNominal: '1.60',
    pressClassRangeMin: null,
    pressClassRangeMax: null,
    manuDate: null,
    manuNo: '',
    tightnessPress: null,
    pressCorrection: '无',
    isNew: '是',
    isRemovedCleaning: '是',
    isComplete: '是',
    isNameplate: '是',
    parity: '离线校验',
    checkMethod: null,
    count: 1
  }
}

/** 在线校验方法（TSG 92-2026 三种在线校验方法） */
const ONLINE_CHECK_METHODS = [
  '采用系统压力源升压开启进行校验',
  '采用其他压力源升压开启进行校验',
  '采用在线校验装置辅助开启进行校验'
]

/** 被保护设备种类（新增/编辑共用；新增「其他」时同步给 C 端单选） */
const PROTECTED_EQUIP_TYPES = ['锅炉', '压力容器', '压力管道', '其他']

const form = reactive(emptyForm())

/** 必填数字校验：表单内数字按两位小数字符串保存，故用自定义校验代替 type:'number' */
const requiredNumber = (msg) => ({
  validator: (_, v) => (v !== '' && v !== null && v !== undefined && Number.isFinite(Number(v)) ? true : new Error(msg)),
  trigger: ['blur', 'change']
})

const rules = {
  setPress: requiredNumber('请输入要求整定压力'),
  diameterNominal: requiredNumber('请输入公称通径'),
  tightnessPress: requiredNumber('请输入密封试验压力'),
  protectedEquipType: { required: true, message: '请选择被保护设备种类', trigger: 'change' },
  equipType: { required: true, message: '请选择设备类型', trigger: 'change' }
}

/** 数字字段转数值 */
function num(s) {
  const n = parseFloat(s)
  return Number.isFinite(n) ? n : null
}

/** 出厂日期按「年月」处理：后端存 YYYY-MM（兼容历史 YYYY-MM-DD），回填取当月 1 号时间戳 */
function parseManuMonth(v) {
  const s = String(v ?? '').trim()
  if (!s) return null
  const m = /^(\d{4})-(\d{2})/.exec(s)
  if (!m) return null
  // 用本地时间构造，避免 UTC 解析造成月份偏移
  const t = new Date(Number(m[1]), Number(m[2]) - 1, 1).getTime()
  return Number.isFinite(t) ? t : null
}

/** 时间戳转 YYYY-MM（本地年月日，不用 toISOString，避免东八区减一天导致月份错位） */
function formatManuMonth(ts) {
  if (!ts && ts !== 0) return ''
  const d = new Date(ts)
  if (!Number.isFinite(d.getTime())) return ''
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  return `${y}-${m}`
}

/** 需要「只允许数字+小数点、固定两位小数」显示的字段 */
const DECIMAL_KEYS = [
  'setPress', 'workingPress', 'designPress', 'tightnessPress',
  'diameterNominal', 'seatSize', 'pressNominal', 'pressClassRangeMin', 'pressClassRangeMax'
]

/** 格式化为两位小数字符串；空值保持空 */
function fmt2(v) {
  if (v === null || v === undefined || v === '') return ''
  const n = Number(v)
  return Number.isFinite(n) ? n.toFixed(2) : ''
}

/** 输入时过滤：只保留数字与第一个小数点 */
function onDecimalInput(key, val) {
  let s = String(val ?? '').replace(/[^\d.]/g, '')
  const dot = s.indexOf('.')
  if (dot !== -1) s = s.slice(0, dot + 1) + s.slice(dot + 1).replace(/\./g, '')
  form[key] = s
}

/** 失焦时补足两位小数（2 → 2.00，2.53 → 2.53） */
function onDecimalBlur(key) {
  form[key] = fmt2(form[key])
}

/** 工作温度：未填、旧数据里的「常温」和占位的「/」都视为空，表单里留空显示占位符「/」 */
function normalizeTemp(v) {
  const s = String(v ?? '').trim()
  return !s || s === '常温' || s === '/' ? '' : s
}

/** 编辑模式回填数据（数字转数值、日期转时间戳） */
function fill(v) {
  Object.assign(form, {
    equipType: v.equipType || '安全阀',
    workingMedia: v.workingMedia || '蒸汽',
    setPress: fmt2(v.setPress),
    workingPress: fmt2(v.workingPress),
    tagNo: v.tagNo || '',
    idNo: v.idNo || '',
    designPress: fmt2(v.designPress),
    workingTemp: normalizeTemp(v.workingTemp),
    protectedEquipType: v.protectedEquipType || '压力容器',
    vavleModel: v.vavleModel || '',
    manufacturer: v.manufacturer || '',
    vavleType: v.vavleType || '弹簧全启式安全阀',
    diameterNominal: fmt2(v.diameterNominal),
    licenseNo: v.licenseNo || '',
    seatSize: fmt2(v.seatSize),
    pressNominal: fmt2(v.pressNominal),
    pressClassRangeMin: fmt2(v.pressClassRangeMin),
    pressClassRangeMax: fmt2(v.pressClassRangeMax),
    manuDate: parseManuMonth(v.manuDate),
    manuNo: v.manuNo || '',
    tightnessPress: fmt2(v.tightnessPress),
    pressCorrection: v.pressCorrection || '无',
    isNew: v.isNew || '是',
    isRemovedCleaning: v.isRemovedCleaning || '是',
    isComplete: v.isComplete || '是',
    isNameplate: v.isNameplate || '是',
    parity: v.parity || '离线校验',
    checkMethod: v.checkMethod || null,
    count: 1
  })
}

/** 打开时初始化：编辑模式回填，新增模式重置并预填安全阀库第一条（供父组件调用） */
function init(v) {
  Object.assign(form, emptyForm())
  if (v && v.id) fill(v)
  else prefillFirst()
  formRef.value?.restoreValidation()
}

/** 新增模式预填：默认填充安全阀库列表的第一条数据（列表未加载时先拉取） */
async function prefillFirst() {
  try {
    let list = store.valveLibrary
    if (!list || !list.length) {
      await store.fetchValves()
      list = store.valveLibrary
    }
    if (list && list.length) fill(list[0])
  } catch {
    /* 列表加载失败时保持空白表单 */
  }
}

onMounted(() => {
  // 页面内嵌（/valve/add）不走 init，挂载时新增模式同样预填
  if (!isEdit.value) prefillFirst()
})

function buildValve() {
  const decimalVals = {}
  DECIMAL_KEYS.forEach((k) => { decimalVals[k] = num(form[k]) })
  return {
    ...form,
    ...decimalVals,
    // 未填工作温度统一存空字符串，展示层会显示为「/」
    workingTemp: normalizeTemp(form.workingTemp),
    // 离线校验没有方法字段
    checkMethod: form.parity === '在线校验' ? form.checkMethod : null,
    manuDate: formatManuMonth(form.manuDate)
  }
}

/** 切回离线校验时清空方法 */
function onParityChange(v) {
  if (v !== '在线校验') form.checkMethod = null
}

/** 清空内容：全部字段清成空白（下拉恢复「请选择」、文本框全空），不回默认值；
 *  校验方式（离线/在线）保持当前选择不清空；提交数量保持 1 */
function clearedForm() {
  const base = emptyForm()
  const out = {}
  Object.keys(base).forEach((k) => {
    if (k === 'count') {
      out[k] = 1
    } else if (typeof base[k] === 'string') {
      out[k] = ''
    } else {
      out[k] = null
    }
  })
  out.parity = form.parity // 校验方式保留当前选择
  return out
}

/** 清空内容：恢复表单空白状态 */
function handleClear() {
  Object.assign(form, clearedForm())
  formRef.value?.restoreValidation()
}

/** 连续添加：功能待确认，暂不处理 */
function handleKeepAdd() {
  // TODO: 连续添加功能待确认后实现
}

async function handleSubmit() {
  try {
    await formRef.value?.validate()
  } catch {
    return
  }
  submitting.value = true
  try {
    if (isEdit.value) {
      emit('confirm', buildValve())
      message.success('保存成功')
    } else {
      // 新增模式：立即写入安全阀库（已有阀门列表即时可查），返回记录带 libId
      const count = Math.max(1, Math.min(form.count || 1, 20))
      const valves = Array.from({ length: count }, (_, i) => buildValve())
      const saved = await store.addLibValves(valves)
      emit('confirm', saved)
      message.success(`已添加 ${saved.length} 台安全阀，并同步至已有阀门库`)
    }
  } catch (e) {
    notifyError(message, e, '保存失败')
  } finally {
    submitting.value = false
  }
}

defineExpose({ init, reset: () => Object.assign(form, emptyForm()) })
</script>

<template>
  <n-form ref="formRef" :model="form" :rules="rules" label-placement="left" label-width="130" size="small">
    <n-divider title-placement="left">基本信息</n-divider>
    <n-grid :cols="3" :x-gap="12">
      <n-form-item-gi label="设备类型" path="equipType">
        <n-select v-model:value="form.equipType" :options="['安全阀', '爆破片装置'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="被保护设备种类" path="protectedEquipType">
        <n-select v-model:value="form.protectedEquipType" :options="PROTECTED_EQUIP_TYPES.map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="工作介质">
        <n-select v-model:value="form.workingMedia" :options="WORKING_MEDIA_OPTIONS" filterable clearable placeholder="可输入过滤，如 CNG / LNG / 蒸汽" />
      </n-form-item-gi>
      <n-form-item-gi label="要求整定压力" path="setPress">
        <n-input-group>
          <n-input :value="form.setPress" @update:value="(v) => onDecimalInput('setPress', v)" @blur="() => onDecimalBlur('setPress')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="工作压力">
        <n-input-group>
          <n-input :value="form.workingPress" @update:value="(v) => onDecimalInput('workingPress', v)" @blur="() => onDecimalBlur('workingPress')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="设计压力">
        <n-input-group>
          <n-input :value="form.designPress" @update:value="(v) => onDecimalInput('designPress', v)" @blur="() => onDecimalBlur('designPress')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="密封试验压力" path="tightnessPress">
        <n-input-group>
          <n-input :value="form.tightnessPress" @update:value="(v) => onDecimalInput('tightnessPress', v)" @blur="() => onDecimalBlur('tightnessPress')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="公称通径" path="diameterNominal">
        <n-input-group>
          <n-input :value="form.diameterNominal" @update:value="(v) => onDecimalInput('diameterNominal', v)" @blur="() => onDecimalBlur('diameterNominal')" style="width: 100%" />
          <n-input-group-label>mm</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="流道直径">
        <n-input-group>
          <n-input :value="form.seatSize" @update:value="(v) => onDecimalInput('seatSize', v)" @blur="() => onDecimalBlur('seatSize')" style="width: 100%" />
          <n-input-group-label>mm</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="公称压力">
        <n-input-group>
          <n-input :value="form.pressNominal" @update:value="(v) => onDecimalInput('pressNominal', v)" @blur="() => onDecimalBlur('pressNominal')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="压力级别范围">
        <n-input-group>
          <n-input :value="form.pressClassRangeMin" @update:value="(v) => onDecimalInput('pressClassRangeMin', v)" @blur="() => onDecimalBlur('pressClassRangeMin')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
          <n-input-group-label>至</n-input-group-label>
          <n-input :value="form.pressClassRangeMax" @update:value="(v) => onDecimalInput('pressClassRangeMax', v)" @blur="() => onDecimalBlur('pressClassRangeMax')" style="width: 100%" />
          <n-input-group-label>MPa</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="工作温度">
        <n-input-group>
          <n-input v-model:value="form.workingTemp" placeholder="/" />
          <n-input-group-label>°C</n-input-group-label>
        </n-input-group>
      </n-form-item-gi>
      <n-form-item-gi label="安装位置">
        <n-input v-model:value="form.tagNo" placeholder="请输入" />
      </n-form-item-gi>
      <n-form-item-gi label="设备代码">
        <n-input v-model:value="form.idNo" placeholder="请输入" />
      </n-form-item-gi>
    </n-grid>

    <n-divider title-placement="left">安全阀信息</n-divider>
    <n-grid :cols="3" :x-gap="12">
      <n-form-item-gi label="安全阀型号">
        <n-input v-model:value="form.vavleModel" placeholder="如 A48Y-16C DN50" />
      </n-form-item-gi>
      <n-form-item-gi label="安全阀类型">
        <n-select v-model:value="form.vavleType" :options="['弹簧全启式安全阀', '弹簧微启式安全阀', '先导式安全阀', '全启式安全阀'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="制造单位">
        <n-input v-model:value="form.manufacturer" placeholder="请输入" />
      </n-form-item-gi>
      <n-form-item-gi label="制造许可证号">
        <n-input v-model:value="form.licenseNo" placeholder="请输入" />
      </n-form-item-gi>
      <n-form-item-gi label="出厂编号">
        <n-input v-model:value="form.manuNo" placeholder="请输入" />
      </n-form-item-gi>
      <n-form-item-gi label="出厂日期">
        <n-date-picker v-model:value="form.manuDate" type="month" format="yyyy-MM" style="width: 100%" />
      </n-form-item-gi>
      <n-form-item-gi label="背压修正">
        <n-input v-model:value="form.pressCorrection" />
      </n-form-item-gi>
      <n-form-item-gi label="是否新阀">
        <n-select v-model:value="form.isNew" :options="['是', '否'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="旧阀是否拆卸清洗">
        <n-select v-model:value="form.isRemovedCleaning" :options="['是', '否'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="阀体及零部件完整">
        <n-select v-model:value="form.isComplete" :options="['是', '否'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="是否有金属铭牌">
        <n-select v-model:value="form.isNameplate" :options="['是', '否'].map((v) => ({ label: v, value: v }))" />
      </n-form-item-gi>
      <n-form-item-gi label="校验方式">
        <n-radio-group v-model:value="form.parity" @update:value="onParityChange">
          <n-space align="center" :size="24">
            <n-radio value="离线校验">离线校验</n-radio>
            <n-radio value="在线校验">在线校验</n-radio>
          </n-space>
        </n-radio-group>
      </n-form-item-gi>
      <n-form-item-gi v-if="form.parity === '在线校验'" label="方法">
        <n-select
          v-model:value="form.checkMethod"
          placeholder="请选择"
          clearable
          :options="ONLINE_CHECK_METHODS.map((v) => ({ label: v, value: v }))"
        />
      </n-form-item-gi>
    </n-grid>

    <div class="footer-wrap">
      <div v-if="!isEdit" class="count-row">
        <span class="count-label">提交数量</span>
        <n-input-number v-model:value="form.count" :min="1" :max="20" style="width: 200px" />
      </div>
      <div class="btn-row">
        <n-button v-if="!isEdit" type="primary" ghost @click="handleKeepAdd">连续添加</n-button>
        <n-button v-perm="submitPerm" type="primary" :loading="submitting" @click="handleSubmit">确认提交</n-button>
        <n-button @click="handleClear">清空内容</n-button>
      </div>
    </div>
  </n-form>
</template>

<style lang="scss" scoped>
.footer-wrap {
  padding-top: 8px;

  .count-row {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    margin-bottom: 16px;

    .count-label {
      font-size: 14px;
      color: #333;
    }
  }

  .btn-row {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 14px;
  }
}
</style>
