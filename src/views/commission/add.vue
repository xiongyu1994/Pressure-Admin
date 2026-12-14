<script setup>
import { notifyError } from '@/utils/apiError'
import { ref, reactive, computed, watch, h, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useMessage } from 'naive-ui'
import { NButton, NSpace, NPopconfirm } from 'naive-ui'
import { useBusinessStore } from '@/store/business'
import ValveFormModal from '@/components/commission/ValveFormModal.vue'
import ValvePoolModal from '@/components/commission/ValvePoolModal.vue'
const props = defineProps({
  /** 弹窗模式：由送检列表「新增」打开，提交成功后只通知父级关闭并刷新，不做路由跳转 */
  modal: { type: Boolean, default: false }
})
const emit = defineEmits(['submitted'])
const router = useRouter()
const message = useMessage()
const store = useBusinessStore()

/* 本页需要：使用单位下拉 + 安全阀库（从库中选择阀门） */
onMounted(() => {
  store.fetchSites().catch(() => {})
  store.fetchUnits().catch(() => {})
  store.fetchValves().catch(() => {})
})

const formRef = ref(null)
const submitting = ref(false)

const form = reactive({
  custId: null,
  address: '',
  client: '',
  clientTel: '',
  applicant: '',
  custAddress: '',
  contact: '',
  contactTel: '',
  examName: store.examUnits[0],
  planReceiverTime: null,
  deliverer: '',
  deliveryTime: Date.now()
})

/* 检验单位默认取当前账号所属站点，兼容异步加载的站点列表 */
watch(
  () => store.examUnits,
  (units) => {
    if (!form.examName && units.length) form.examName = units[0]
  }
)

const rules = {
  custId: { required: true, message: '请选择使用单位', trigger: ['change','blur'],type:'number'},
  address: { required: true, message: '请输入使用单位地址', trigger: 'blur' },
  client: { required: true, message: '请输入使用单位联系人', trigger: 'blur' },
  clientTel: { required: true, message: '请输入使用单位联系电话', trigger: 'blur' },
  examName: { required: true, message: '请选择检验单位', trigger: 'change' }
}

/* 选择使用单位后仅带出「使用单位」自身的信息；
   委托单位 / 委托单位地址 / 委托人 / 委托人联系电话 为独立录入，不随使用单位联动 */
function onCustChange(v) {
  const u = store.units.find((x) => x.id === v)
  if (u) {
    if (!form.address) form.address = u.address || ''
    if (!form.client) form.client = u.client || ''
    if (!form.clientTel) form.clientTel = u.clientTel || ''
  }
}

/* ---------------- 安全阀清单 ---------------- */
const valves = ref([])

const valveColumns = [
  {
    title: '操作',
    key: 'actions',
    width: 180,
    render(_, i) {
      return h(NSpace, { size: 4 }, {
        default: () => [
          h(
            NButton,
            { size: 'tiny', type: 'primary', quaternary: true, onClick: () => editValve(i) },
            { default: () => '编辑' }
          ),
          h(
            NButton,
            { size: 'tiny', type: 'primary', quaternary: true, onClick: () => copyValve(i) },
            { default: () => '复制' }
          ),
          h(
            NPopconfirm,
            { onPositiveClick: () => removeValve(i) },
            {
              trigger: () =>
                h(NButton, { size: 'tiny', type: 'error', quaternary: true }, { default: () => '删除' }),
              default: () => '确定删除该安全阀吗？'
            }
          )
        ]
      })
    }
  },
  { title: '#', key: 'idx', width: 50, render: (_, i) => i + 1 },
  { title: '安全阀型号', key: 'vavleModel', width: 160, ellipsis: { tooltip: true } },
  { title: '公称通径mm', key: 'diameterNominal', width: 95 },
  { title: '出厂编号', key: 'manuNo', width: 130, ellipsis: { tooltip: true } },
  { title: '工作压力MPa', key: 'workingPress', width: 105 },
  { title: '要求整定压力MPa', key: 'setPress', width: 125 },
  { title: '安装位置', key: 'tagNo', width: 120, ellipsis: { tooltip: true } },
  { title: '工作介质', key: 'workingMedia', width: 110, ellipsis: { tooltip: true } },
  { title: '制造单位', key: 'manufacturer', width: 180, ellipsis: { tooltip: true } },
  { title: '整定压力范围MPa', width: 130, render: (r) => `${r.pressClassRangeMin ?? '-'} - ${r.pressClassRangeMax ?? '-'}` },
  { title: '制造许可证号', key: 'licenseNo', width: 150, ellipsis: { tooltip: true } },
  { title: '密封试验压力MPa', key: 'tightnessPress', width: 125 },
  { title: '设备代码', key: 'idNo', width: 140, ellipsis: { tooltip: true } },
  { title: '设计压力MPa', key: 'designPress', width: 100 }
]

function addFromLibrary(picked) {
  // 行内复制传单条，批量复制传数组；剔除池数据的业务字段，保留字段供后端入库
  // 复制（copy 事件）不带 libId → 后端生成新的安全阀库记录；确认提交带 libId → 复用原库记录
  const arr = Array.isArray(picked) ? picked : [picked]
  const rows = arr.map((v) => {
    const {
      id: _i,
      custName: _cn,
      checkCode: _cc,
      checkStatus: _cs,
      createTime: _ct,
      updateTime: _ut,
      ...fields
    } = v
    return fields
  })
  valves.value.push(...rows)
}

/* 安全阀列表「批量送检」跳转过来：预填勾选的阀门清单 */
onMounted(() => {
  if (store.batchInspectValves && store.batchInspectValves.length) {
    const picked = store.batchInspectValves
    store.batchInspectValves = []
    addFromLibrary(picked)
    message.success(`已带入 ${picked.length} 台待送检安全阀`)
  }
})

function addNewValves(list) {
  valves.value.push(...list)
}

function copyValve(i) {
  // 复制 = 再复制一条数据：去掉 libId，委托单提交时后端会为副本生成新的安全阀库记录
  const { libId: _lib, ...rest } = valves.value[i]
  valves.value.splice(i + 1, 0, rest)
}

/* 安全阀清单行编辑：回填当前行到独立的表单弹窗，保存后原位替换 */
const editValveShow = ref(false)
const editingValve = ref(null)
const editingIndex = ref(-1)

function editValve(i) {
  editingIndex.value = i
  // 清单行来自阀门池/新增，均带 libId；ValveForm 以 id 判定编辑模式，用 libId 作为 id 触发回填
  const row = valves.value[i]
  editingValve.value = { ...row, id: row.libId || row.id }
  editValveShow.value = true
}

function onEditValveConfirm(payload) {
  if (editingIndex.value >= 0 && valves.value[editingIndex.value]) {
    const libId = valves.value[editingIndex.value].libId
    valves.value[editingIndex.value] = { ...payload, libId }
  }
  editValveShow.value = false
  editingValve.value = null
  editingIndex.value = -1
}

function removeValve(i) {
  valves.value.splice(i, 1)
}

/* ---------------- 提交 ---------------- */
const pickerShow = ref(false)
const valveFormShow = ref(false)

async function handleSubmit() {
  try {
    await formRef.value?.validate()
  } catch(err) {
    console.log("errrr",err)
    return
  }
  if (!valves.value.length) {
    message.warning('请至少添加一台安全阀')
    return
  }
  submitting.value = true
  try {
    const res = await store.createCommission({
      ...form,
      planReceiverTime: form.planReceiverTime ? new Date(form.planReceiverTime).toLocaleString('zh-CN', { hour12: false }) : '',
      deliveryTime: form.deliveryTime ? new Date(form.deliveryTime).toLocaleString('zh-CN', { hour12: false }) : '',
      valves: valves.value
    })
    message.success(res?.code ? `委托单 ${res.code} 提交成功，等待手机签名` : '委托单提交成功，等待手机签名')
    if (props.modal) {
      emit('submitted', res)
    } else {
      router.push('/commission/list')
    }
  } catch (e) {
    notifyError(message, e, '提交失败')
  } finally {
    submitting.value = false
  }
}

const unitOptions = computed(() => store.units.map((u) => ({ label: u.name, value: u.id })))
</script>

<template>
  <div class="page-card">
    <n-card embedded title="基本信息" size="small" style="margin-bottom: 14px">
      <template #header-extra>
        <n-space align="center" :size="10">
          <n-text depth="3" style="font-size: 12px">
            委托单号由系统自动生成：WTD + 年月 + 递增序号（如 WTD20261101）
          </n-text>
          <n-tag type="info" size="small" :bordered="false">新增委托单</n-tag>
        </n-space>
      </template>
      <n-form ref="formRef" :model="form" :rules="rules" label-placement="left" size="small">
        <n-grid :cols="3" :x-gap="14">
          <n-form-item-gi label="使用单位" path="custId">
            <n-select
              v-model:value="form.custId"
              :options="unitOptions"
              filterable
              placeholder="请选择使用单位"
              @update:value="onCustChange"
            />
          </n-form-item-gi>
          <n-form-item-gi label="使用单位地址" path="address">
            <n-input v-model:value="form.address" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="使用单位联系人" path="client">
            <n-input v-model:value="form.client" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="使用单位联系电话" path="clientTel">
            <n-input v-model:value="form.clientTel" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="委托单位" path="applicant">
            <n-input v-model:value="form.applicant" placeholder="请输入委托单位" />
          </n-form-item-gi>
          <n-form-item-gi label="委托单位地址" path="custAddress">
            <n-input v-model:value="form.custAddress" placeholder="请输入委托单位地址" />
          </n-form-item-gi>
          <n-form-item-gi label="委托人" path="contact">
            <n-input v-model:value="form.contact" placeholder="请输入委托人" />
          </n-form-item-gi>
          <n-form-item-gi label="委托人联系电话" path="contactTel">
            <n-input v-model:value="form.contactTel" placeholder="请输入委托人联系电话" />
          </n-form-item-gi>
          <n-form-item-gi label="检验单位" path="examName">
            <n-select v-model:value="form.examName" :options="store.examUnits.map((v) => ({ label: v, value: v }))" />
          </n-form-item-gi>
        </n-grid>
      </n-form>
    </n-card>

    <div class="valve-head">
      <span class="valve-title">安全阀清单（{{ valves.length }} 台）</span>
      <n-space>
        <n-button size="small" type="info" v-perm="'commission:add:valve'" @click="valveFormShow = true">新增安全阀</n-button>
        <n-button size="small" type="primary" v-perm="'commission:add:valve'" @click="pickerShow = true">选择已有阀门</n-button>
      </n-space>
    </div>
    <n-data-table
      size="small"
      :columns="valveColumns"
      :data="valves"
      :scroll-x="1850"
      max-height="320"
      :pagination="false"
    />

    <div class="submit-bar">
      <n-button type="primary" size="large" v-perm="'commission:add:submit'" :loading="submitting" @click="handleSubmit">确认提交</n-button>
    </div>

    <ValvePoolModal v-model:show="pickerShow" @confirm="addFromLibrary" @copy="addFromLibrary" />
    <ValveFormModal v-model:show="valveFormShow" submit-perm="commission:add:valve" @confirm="addNewValves" />
    <!-- 安全阀清单行编辑：传 valve 进入回填模式，保存后原位替换该行 -->
    <ValveFormModal
      v-model:show="editValveShow"
      :valve="editingValve"
      submit-perm="commission:add:valve"
      @confirm="onEditValveConfirm"
    />
  </div>
</template>

<style lang="scss" scoped>
.valve-head {
  display: flex;
  align-items: center;
  margin-bottom: 10px;

  .valve-title {
    font-size: 14px;
    font-weight: 600;
    padding-left: 8px;
    border-left: 3px solid $primary;
  }
}

.submit-bar {
  display: flex;
  justify-content: center;
  margin-top: 20px;
}
</style>
