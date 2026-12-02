<template>
  <v-card v-if="gauges.length" class="rounded-lg mb-6" elevation="2" data-testid="trip-conditions">
    <v-card-title class="d-flex align-center py-4 cursor-pointer" @click="open = !open">
      <v-icon :icon="mdiWeatherRainy" class="mr-2 text-primary" />
      <span class="font-weight-bold">Conditions on the day</span>
      <v-spacer />
      <v-icon :icon="open ? mdiChevronUp : mdiChevronDown" size="small" />
    </v-card-title>

    <v-card-text v-if="!open" class="pt-0 d-flex flex-wrap ga-2">
      <v-chip v-for="g in gauges" :key="`${g.type}${g.ref}`" size="small" :color="summaryBand(g)?.color" label>
        {{ summary(g) }}
      </v-chip>
    </v-card-text>

    <v-card-text v-else class="pt-0">
      <div class="text-body-small text-medium-emphasis mb-3">Environment Agency gauges for this cave's catchment</div>

      <template v-for="g in gauges" :key="`${g.type}${g.ref}`">
        <div v-if="g.type === 'river'" class="border rounded-lg pa-3 mb-3" data-testid="trip-conditions-river">
          <div class="d-flex align-center ga-2">
            <span class="font-weight-bold">{{ g.name }}</span>
            <v-spacer />
            <v-chip v-if="riverBand(g)" size="small" :color="riverBand(g).color" label>{{ riverBand(g).label }}</v-chip>
          </div>
          <div class="d-flex align-baseline flex-wrap ga-2 mt-1">
            <span class="text-headline-small">{{ metres(g.readings.entry.value) }}</span>
            <span class="text-body-small text-medium-emphasis">at entry, {{ time(g.readings.entry.time) }}<template v-if="percentileText(g)"> · {{ percentileText(g) }}</template></span>
          </div>
          <div v-if="g.readings.series?.length > 1" style="height: 90px;" class="mt-2">
            <Line :data="sparkData(g)" :options="sparkOptions(g)" :plugins="[undergroundPlugin]" />
          </div>
          <div v-if="underground(g)" class="text-body-small text-medium-emphasis mt-1">{{ underground(g) }}</div>

          <template v-if="g.statistics?.level">
            <v-divider class="my-3" />
            <div v-if="g.now" class="d-flex align-center flex-wrap ga-2 mb-2">
              <v-chip size="small" :color="difference(g).color" label data-testid="trip-conditions-difference">{{ difference(g).label }}</v-chip>
              <span class="text-body-small">{{ metres(g.now.value) }} at {{ time(g.now.time) }}</span>
            </div>
            <GaugeDistribution
              :context="g.statistics.level"
              :period-start="g.statistics.period_start"
              :period-end="g.statistics.period_end"
              unit="m"
              kind="level"
              noun="readings"
              sample-description="15-minute river levels"
              title="Then vs now"
              value-label="Trip"
              initial-scope="month"
              :compare="g.now ? { value: g.now.value, label: 'Now' } : null"
              :color="'#43A047'"
              :chart-id="`trip-conditions-${g.ref}`"
            />
          </template>
        </div>

        <div v-else class="border rounded-lg pa-3 mb-3" data-testid="trip-conditions-rain">
          <div class="d-flex align-center ga-2">
            <span class="font-weight-bold">{{ g.name }} rain gauge</span>
            <v-spacer />
            <v-chip v-if="rainBand(g)" size="small" :color="rainBand(g).color" label>{{ rainBand(g).label }} week</v-chip>
          </div>
          <div v-for="row in rainRows(g)" :key="row.label" class="d-flex ga-2 text-body-small mt-1">
            <span class="text-medium-emphasis text-no-wrap">{{ row.label }}</span>
            <v-spacer />
            <span class="text-right"><b>{{ row.value }}</b><span v-if="row.note" class="text-medium-emphasis"> · {{ row.note }}</span></span>
          </div>
          <div v-if="g.now" class="text-body-small text-medium-emphasis mt-2">
            Now: {{ mm(g.now.last_24h_mm) }} in the last 24 hours<template v-if="g.now.last_7d_mm !== null">, {{ mm(g.now.last_7d_mm) }} in the last 7 days</template>.
          </div>
        </div>
      </template>
    </v-card-text>
  </v-card>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue'
import { Line } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, Filler, LinearScale, LineElement, PointElement, Tooltip } from 'chart.js'
import { mdiChevronDown, mdiChevronUp, mdiWeatherRainy } from '@mdi/js'
import moment from 'moment'
import { api } from '@/plugins/api'
import GaugeDistribution from '@/components/GaugeDistribution.vue'
import { describePercentile, monthName, percentileBand } from '@/utilities/gaugeStats'

ChartJS.register(CategoryScale, Filler, LinearScale, LineElement, PointElement, Tooltip)

const props = defineProps({
  trip: { type: Object, required: true },
})

const gauges = ref([])
const open = ref(false)

const load = async () => {
  gauges.value = []
  try {
    const { data } = await api.get(`/api/trips/${props.trip.id}/conditions`)
    gauges.value = (data.data?.gauges || []).filter(g => g.type !== 'river' || g.readings?.entry)
  } catch {
    // An optional extra: the trip page stands without it.
  }
}

onMounted(load)
watch(() => props.trip.id, load)

const metres = v => `${Number(v).toFixed(2)} m`
const mm = v => `${Number(v).toFixed(1)} mm`
const time = t => moment(t).format('HH:mm')
const month = () => monthName(moment(props.trip.start_time).month() + 1)

const ordinal = n => {
  const s = ['th', 'st', 'nd', 'rd']
  const v = n % 100
  return n + (s[(v - 20) % 10] || s[v] || s[0])
}

const riverBand = g => {
  const level = g.statistics?.level
  if (!level) return null
  const band = percentileBand(level.month_percentile ?? level.percentile)
  if (!band) return null
  return { ...band, label: level.month_percentile !== null ? `${band.label} for ${month()}` : band.label }
}

const percentileText = g => {
  const level = g.statistics?.level
  if (!level) return null
  if (level.month_percentile !== null) return `${ordinal(Math.round(level.month_percentile))} percentile for ${month()}`
  return level.percentile !== null ? `${ordinal(Math.round(level.percentile))} percentile` : null
}

const rainBand = g => percentileBand(g.statistics?.weekly?.percentile, 'rain')

const summaryBand = g => (g.type === 'river' ? riverBand(g) : rainBand(g))

const summary = g => {
  if (g.type === 'river') {
    const band = riverBand(g)
    return `${g.name} ${metres(g.readings.entry.value)}${band ? ` · ${band.label}` : ''}`
  }
  const week = g.readings.before_7d
  return week !== null ? `${g.name} ${mm(week)} in the week before` : `${g.name} ${mm(g.readings.before_24h)} in the day before`
}

const underground = g => {
  const { entry, exit, peak } = g.readings
  if (!exit) return null
  const change = exit.value - entry.value
  const cm = Math.round(Math.abs(change) * 100)
  const peakText = peak && peak.value > Math.max(entry.value, exit.value) + 0.005
    ? `, peaking at ${metres(peak.value)} around ${time(peak.time)}`
    : ''
  if (cm < 1) return `Steady while you were underground${peakText}.`
  return `${change > 0 ? 'Rose' : 'Fell'} ${cm} cm while you were underground${peakText}.`
}

const difference = g => {
  const diff = g.now.value - g.readings.entry.value
  const cm = Math.round(Math.abs(diff) * 100)
  if (cm < 2) return { label: 'About the same now', color: 'success' }
  return diff > 0
    ? { label: `${cm} cm higher now`, color: 'red' }
    : { label: `${cm} cm lower now`, color: 'blue' }
}

const rainRows = g => {
  const { before_24h: day, before_7d: week, during } = g.readings
  const stats = g.statistics || {}
  const note = context => (context?.percentile !== null && context?.percentile !== undefined
    ? describePercentile(context.percentile, { kind: 'rain', noun: context === stats.weekly ? 'weeks' : 'days' }).toLowerCase()
    : null)
  const rows = [{ label: 'Day before', value: mm(day), note: note(stats.daily) }]
  if (week !== null) rows.push({ label: 'Week before', value: mm(week), note: note(stats.weekly) })
  if (during !== null) rows.push({ label: 'Underground', value: mm(during) })
  return rows
}

const sparkData = g => ({
  labels: g.readings.series.map(([t]) => time(t)),
  datasets: [{
    data: g.readings.series.map(([, v]) => v),
    borderColor: '#43A047',
    borderWidth: 2,
    pointRadius: 0,
    tension: 0.3,
  }],
})

const nearestIndex = (series, t) => {
  const target = moment(t).valueOf()
  let best = 0
  series.forEach(([time], i) => {
    if (Math.abs(moment(time).valueOf() - target) < Math.abs(moment(series[best][0]).valueOf() - target)) best = i
  })
  return best
}

const sparkOptions = g => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: false,
  plugins: {
    legend: { display: false },
    tooltip: { callbacks: { label: item => metres(item.parsed.y) } },
    underground: {
      from: nearestIndex(g.readings.series, props.trip.start_time),
      to: nearestIndex(g.readings.series, props.trip.end_time || props.trip.start_time),
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { autoSkip: true, maxTicksLimit: 4, maxRotation: 0, font: { size: 10 } } },
    y: { grid: { color: 'rgba(0,0,0,0.05)' }, ticks: { maxTicksLimit: 3, font: { size: 10 }, callback: v => Number(v).toFixed(2) } },
  },
})

// Shades the time between entry and exit.
const undergroundPlugin = {
  id: 'underground',
  beforeDatasetsDraw(chart, _args, opts) {
    if (opts?.from === undefined) return
    const left = chart.scales.x.getPixelForValue(opts.from)
    const right = chart.scales.x.getPixelForValue(opts.to)
    const { top, bottom } = chart.chartArea
    const ctx = chart.ctx
    ctx.save()
    ctx.fillStyle = 'rgba(55, 71, 79, 0.08)'
    ctx.fillRect(left, top, Math.max(1, right - left), bottom - top)
    if (right - left > 60) {
      ctx.font = '10px sans-serif'
      ctx.fillStyle = '#546E7A'
      ctx.textAlign = 'center'
      ctx.fillText('underground', (left + right) / 2, top + 11)
    }
    ctx.restore()
  },
}
</script>
