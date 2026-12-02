<template>
  <div class="gauge-distribution">
    <div class="d-flex align-center flex-wrap ga-2 mb-2">
      <span class="text-body-medium font-weight-medium">{{ title }}</span>
      <v-spacer />
      <slot name="actions" />
      <v-btn-toggle
        v-model="scope"
        density="compact"
        variant="outlined"
        divided
        mandatory
        class="gauge-distribution__scope"
      >
        <v-btn value="all" size="small">All year</v-btn>
        <v-btn value="month" size="small" :disabled="!hasMonth">{{ month }}</v-btn>
      </v-btn-toggle>
    </div>

    <div class="d-flex align-center flex-wrap ga-2 mb-2">
      <v-chip v-if="band" size="small" :color="band.color" label data-testid="distribution-band">
        {{ band.label }}{{ scope === 'month' ? ` for ${month}` : '' }}
      </v-chip>
      <span class="text-body-small" data-testid="distribution-sentence">{{ sentence }}</span>
    </div>

    <div style="height: 170px;">
      <Bar
        :id="chartId"
        :data="chartData"
        :options="chartOptions"
        :plugins="[markerPlugin]"
      />
    </div>

    <div class="text-body-small text-medium-emphasis mt-2" data-testid="distribution-caption">
      {{ caption }}
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, BarElement, CategoryScale, LinearScale, Tooltip } from 'chart.js'
import moment from 'moment'
import { binIndex, describePercentile, monthName, percentileBand, shares } from '@/utilities/gaugeStats'

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip)

const props = defineProps({
  // One series of the API's gauge statistics: value, percentile, month,
  // month_percentile, histogram {edges, counts, month_counts}, …
  context: { type: Object, required: true },
  periodStart: { type: String, default: null },
  periodEnd: { type: String, default: null },
  unit: { type: String, default: 'm' },
  // 'level' (river) or 'rain' — changes the wording, not the maths.
  kind: { type: String, default: 'level' },
  // What one sample is: "readings", "days" or "weeks".
  noun: { type: String, default: 'readings' },
  // Describes the samples for the caption, e.g. "15-minute river levels".
  sampleDescription: { type: String, default: '' },
  title: { type: String, default: 'How this compares' },
  valueLabel: { type: String, default: 'Now' },
  trend: { type: String, default: null },
  // [low, high] shaded behind the bars, e.g. the EA typical range.
  typicalRange: { type: Array, default: null },
  color: { type: String, default: '#1E88E5' },
  // A second value to mark against the first, e.g. { value: 1.16, label: 'Now' }.
  compare: { type: Object, default: null },
  initialScope: { type: String, default: 'all' },
  chartId: { type: String, default: 'gauge-distribution' },
})

const month = computed(() => monthName(props.context.month))
const hasMonth = computed(() => !!props.context.histogram?.month_counts && props.context.month_samples > 0)

const scope = ref(props.initialScope === 'month' && hasMonth.value ? 'month' : 'all')
const decimals = computed(() => (props.unit === 'm' ? 2 : 1))
const fmt = v => `${Number(v).toFixed(decimals.value)} ${props.unit}`

const percentile = computed(() => (scope.value === 'month' ? props.context.month_percentile : props.context.percentile))
const band = computed(() => percentileBand(percentile.value, props.kind))

const since = computed(() => (props.periodStart ? moment(props.periodStart).format('MMM YYYY') : null))
const years = computed(() => {
  if (!props.periodStart || !props.periodEnd) return null
  return `${moment(props.periodStart).format('YYYY')}–${moment(props.periodEnd).format('YYYY')}`
})

const sentence = computed(() => {
  const value = props.context.value
  if (value === null || value === undefined) return 'No current value to compare.'

  // Rain is zero most of the time, so a dry spell is described as such.
  if (props.kind === 'rain' && value === 0) {
    const dry = props.context.dry_fraction
    return dry
      ? `No rain — ${Math.round(dry * 100)}% of days are dry here.`
      : `No rain over this period.`
  }

  const noun = scope.value === 'month' ? `${month.value} ${props.noun}` : props.noun
  const text = describePercentile(percentile.value, { kind: props.kind, noun })
  const when = scope.value === 'month' ? (years.value ? ` (${years.value})` : '') : (since.value ? ` since ${since.value}` : '')
  return `${text}${when}.`
})

const caption = computed(() => {
  const parts = []
  const samples = scope.value === 'month' ? props.context.month_samples : props.context.samples
  const what = props.sampleDescription || props.noun
  if (props.periodStart && props.periodEnd) {
    parts.push(`${Number(samples).toLocaleString()} ${what}, ${moment(props.periodStart).format('D MMM YYYY')} – ${moment(props.periodEnd).format('D MMM YYYY')}, from the Environment Agency archive. Recalculated yearly.`)
  }
  const median = scope.value === 'month' ? props.context.month_median : props.context.median
  if (median !== null && median !== undefined) {
    parts.push(`Median ${fmt(median)}.`)
  }
  if (props.typicalRange) parts.push('Shaded: EA typical range.')
  return parts.join(' ')
})

const edges = computed(() => props.context.histogram?.edges || [])
const counts = computed(() => {
  const h = props.context.histogram || {}
  return scope.value === 'month' && h.month_counts ? h.month_counts : (h.counts || [])
})

const binLabel = i => {
  const e = edges.value
  const last = e.length - 2
  if (i === 0) return `≤ ${fmt(e[1])}`
  if (i === last) return `≥ ${fmt(e[last])}`
  return `${Number(e[i]).toFixed(decimals.value)}–${fmt(e[i + 1])}`
}

const hexToRgba = (hex, alpha) => {
  const r = parseInt(hex.slice(1, 3), 16)
  const g = parseInt(hex.slice(3, 5), 16)
  const b = parseInt(hex.slice(5, 7), 16)
  return `rgba(${r}, ${g}, ${b}, ${alpha})`
}

const chartData = computed(() => {
  const current = binIndex(props.context.value, edges.value)
  return {
    labels: counts.value.map((_, i) => binLabel(i)),
    datasets: [{
      label: scope.value === 'month' ? `${month.value} ${props.noun}` : props.noun,
      data: shares(counts.value),
      backgroundColor: counts.value.map((_, i) => (i === current ? props.color : hexToRgba(props.color, 0.28))),
      borderWidth: 0,
      barPercentage: 1,
      categoryPercentage: 0.92,
    }],
  }
})

const arrow = trend => ({ Rising: ' ↑', Falling: ' ↓' }[trend] || '')

// The end bins hold the extremes, so a value past them is drawn at the edge
// and labelled as off the scale.
const labelFor = (value, name, trend = null) => {
  if (value === null || value === undefined) return null
  const label = `${name} ${fmt(value)}${arrow(trend)}`
  const e = edges.value
  if (e.length && value > e[e.length - 1]) return `${label} — off the scale ▸`
  if (e.length && value < e[0]) return `◂ off the scale — ${label}`
  return label
}

const markerLabel = computed(() => labelFor(props.context.value, props.valueLabel, props.trend))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: false,
  layout: { padding: { top: props.compare ? 36 : 20, right: 4 } },
  plugins: {
    legend: { display: false },
    tooltip: {
      callbacks: {
        title: items => binLabel(items[0].dataIndex),
        label: item => `${item.parsed.y.toFixed(1)}% of ${item.dataset.label}`,
      },
    },
    gaugeMarker: {
      value: props.context.value,
      label: markerLabel.value,
      edges: edges.value,
      typicalRange: props.typicalRange,
      color: props.color,
      compare: props.compare
        ? { value: props.compare.value, label: labelFor(props.compare.value, props.compare.label || 'Now') }
        : null,
    },
  },
  scales: {
    x: {
      grid: { display: false },
      ticks: {
        autoSkip: true,
        maxTicksLimit: 6,
        maxRotation: 0,
        callback: (_, i) => Number(edges.value[i]).toFixed(decimals.value),
      },
      title: { display: true, text: props.unit === 'm' ? 'Level (m)' : 'Rainfall (mm)' },
    },
    y: {
      beginAtZero: true,
      ticks: { callback: v => `${v}%`, maxTicksLimit: 4 },
      title: { display: true, text: `% of ${props.noun}` },
    },
  },
}))

// Maps a value onto the category axis: bins are equal width, so it's a linear
// interpolation from the left edge of the first bar to the right of the last.
const pixelFor = (chart, value, edges) => {
  const x = chart.scales.x
  const bins = edges.length - 1
  if (!x || bins < 1) return null
  const binWidth = bins > 1 ? x.getPixelForValue(1) - x.getPixelForValue(0) : chart.chartArea.right - chart.chartArea.left
  const left = x.getPixelForValue(0) - binWidth / 2
  const fraction = (value - edges[0]) / (edges[bins] - edges[0])
  return left + Math.max(0, Math.min(1, fraction)) * bins * binWidth
}

const markerPlugin = {
  id: 'gaugeMarker',
  beforeDatasetsDraw(chart, _args, opts) {
    if (!opts?.typicalRange || !opts.edges?.length) return
    const [low, high] = opts.typicalRange
    const left = pixelFor(chart, low, opts.edges)
    const right = pixelFor(chart, high, opts.edges)
    if (left === null || right === null) return
    const area = chart.chartArea
    const ctx = chart.ctx
    ctx.save()
    ctx.fillStyle = 'rgba(76, 175, 80, 0.10)'
    ctx.fillRect(left, area.top, right - left, area.bottom - area.top)
    ctx.restore()
  },
  afterDatasetsDraw(chart, _args, opts) {
    if (!opts?.edges?.length) return
    drawMarker(chart, opts.value, opts.label, opts.edges, '#263238', 7)
    if (opts.compare) drawMarker(chart, opts.compare.value, opts.compare.label, opts.edges, '#D32F2F', 23)
  },
}

function drawMarker(chart, value, label, edges, color, labelOffset) {
  if (value === null || value === undefined) return
  const px = pixelFor(chart, value, edges)
  if (px === null) return
  const area = chart.chartArea
  const ctx = chart.ctx
  ctx.save()
  ctx.strokeStyle = color
  ctx.lineWidth = 2
  ctx.setLineDash([4, 3])
  ctx.beginPath()
  ctx.moveTo(px, area.top - labelOffset + 7)
  ctx.lineTo(px, area.bottom)
  ctx.stroke()
  ctx.setLineDash([])
  if (label) {
    ctx.font = '600 11px sans-serif'
    const width = ctx.measureText(label).width
    // Keep the label inside the chart when the marker is near an edge.
    let align = 'center'
    if (px - width / 2 < area.left) align = 'left'
    else if (px + width / 2 > area.right) align = 'right'
    ctx.textAlign = align
    ctx.fillStyle = color
    ctx.fillText(label, px, area.top - labelOffset)
  }
  ctx.restore()
}
</script>
