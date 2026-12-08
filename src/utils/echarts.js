// src/utils/echarts.js
// B 端 ECharts 按需注册入口：避免整包 echarts 打进产物。
// 业务用到：折线/柱状/饼图 + 直角坐标系/提示框/图例 + Canvas 渲染。
// 新增其他图表形态或组件时，先在这里补注册，再在业务组件中使用。
import * as echarts from 'echarts/core'
import { LineChart, BarChart, PieChart } from 'echarts/charts'
import { GridComponent, TooltipComponent, LegendComponent, AxisPointerComponent } from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'

echarts.use([
  LineChart,
  BarChart,
  PieChart,
  GridComponent,
  TooltipComponent,
  LegendComponent,
  AxisPointerComponent,
  CanvasRenderer
])

export default echarts
