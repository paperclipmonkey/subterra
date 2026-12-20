<template>
  <v-container fluid class="pa-0">
    <div v-if="loading" class="d-flex flex-column align-center text-center pa-4">
      <v-progress-circular indeterminate color="primary" class="mb-3" />
      <span class="text-body-small text-medium-emphasis">
        Fetching weather and rainfall data&hellip; this can take a little longer than usual, as the Environment Agency's service is sometimes slow to respond.
      </span>
    </div>

    <v-alert v-else-if="error" type="error" variant="tonal" class="ma-4">
      {{ error }}
    </v-alert>

    <div v-else-if="weatherData">
      <!-- Current Weather -->
      <v-card v-if="weatherData.currently" class="mb-4 rounded-lg" elevation="0" color="blue-grey-darken-4">
        <v-card-text class="pa-6">
          <div class="d-flex align-center text-body-small text-blue-grey-lighten-2 mb-3 flex-wrap">
            <v-icon :icon="mdiMapMarker" size="16" class="mr-1 text-blue-grey-lighten-3" />
            <span class="text-blue-grey-lighten-4 font-weight-medium mr-1">{{ caveName }}</span>
            <span v-if="location.lat">&middot; forecast for the cave entrance ({{ Number(location.lat).toFixed(4) }}, {{ Number(location.lng).toFixed(4) }})</span>
          </div>
          <div class="d-flex align-center">
            <div class="flex-grow-1">
              <div class="text-headline-large font-weight-light text-white mb-1">
                {{ Math.round(weatherData.currently.temperature) }}°C
              </div>
              <div class="text-body-large text-blue-grey-lighten-3 mb-0">
                {{ weatherData.currently.summary }}
              </div>
              <div class="text-body-small text-blue-grey-lighten-2">
                Feels like {{ Math.round(weatherData.currently.apparentTemperature) }}°C
              </div>
            </div>
            <v-icon size="64" class="text-white opacity-80">
              {{ getWeatherIcon(weatherData.currently.icon) }}
            </v-icon>
          </div>
          
          <!-- Additional Details -->
          <v-divider class="my-4 border-opacity-25" />
          <v-row dense class="text-blue-grey-lighten-3">
            <v-col cols="6">
              <div class="text-body-small">Wind</div>
              <div class="text-body-medium">{{ Math.round(weatherData.currently.windSpeed) }} km/h</div>
            </v-col>
            <v-col cols="6">
              <div class="text-body-small">Humidity</div>
              <div class="text-body-medium">{{ Math.round(weatherData.currently.humidity * 100) }}%</div>
            </v-col>
          </v-row>
          <div class="text-body-small text-blue-grey-lighten-2 mt-4">
            Forecast and observed rainfall data from
            <a href="https://pirateweather.net/" target="_blank" rel="noopener" class="text-blue-grey-lighten-4">Pirate Weather</a>
          </div>
        </v-card-text>
      </v-card>

      <v-row>
        <v-col cols="12">
          <!-- Combined Precipitation Timeline (observed + forecast) -->
          <v-card class="mb-4 rounded-lg" elevation="1">
            <v-card-title class="text-body-large font-weight-bold">Precipitation at {{ caveName }}</v-card-title>
            <v-card-subtitle>Last 7 days observed &middot; next 48 hours forecast &middot; via Pirate Weather</v-card-subtitle>
            <v-card-text>
              <v-progress-linear v-if="!historicData" indeterminate height="2" class="mb-2" />
              <div style="height: 320px;">
                <Line
                  id="precipitation-timeline-chart"
                  :options="combinedChartOptions"
                  :data="combinedChartData"
                  :plugins="[nowLinePlugin]"
                />
              </div>
            </v-card-text>
          </v-card>
        </v-col>

        <v-col v-if="weatherData.river_levels && weatherData.river_levels.length > 0" cols="12">
          <!-- River Level Charts (One per gauge) -->
          <v-card v-for="(gauge, index) in weatherData.river_levels" :key="`river-${gauge.ref || gauge.rloi_id}`" class="mb-4 rounded-lg" elevation="1" :data-testid="`river-gauge-${gauge.ref || gauge.rloi_id}`">
            <v-card-title class="text-body-large font-weight-bold d-flex justify-space-between align-center flex-wrap ga-2 text-wrap">
              <div>
                {{ gauge.name }}
                <span class="text-body-small text-medium-emphasis ml-2">Last 24h</span>
              </div>
              <v-chip v-if="hasTypicalRange(gauge)" size="small" :color="getStateColor(gauge.state)" label>
                {{ stateLabel(gauge.state) }}
              </v-chip>
            </v-card-title>

            <v-card-text>
              <div class="d-flex align-center mb-3">
                <div class="text-headline-large font-weight-light mr-4">
                  {{ gauge.latest_value?.toFixed(2) }}m
                </div>
                <div class="d-flex flex-column">
                  <span class="text-body-small text-medium-emphasis">Current level &middot; {{ formatReadingTime(gauge.latest_time) }}</span>
                  <div class="d-flex align-center flex-wrap">
                    <v-icon :icon="getTrendIcon(gauge.trend)" size="small" :color="getTrendColor(gauge.trend)" class="mr-1" />
                    <span class="text-body-medium mr-2" :class="`text-${getTrendColor(gauge.trend)}`">{{ gauge.trend }}</span>
                    <span v-if="describeChange(gauge.trend_change, gauge.trend_minutes)" class="text-body-small text-medium-emphasis">
                      {{ describeChange(gauge.trend_change, gauge.trend_minutes) }}
                    </span>
                  </div>
                </div>
              </div>

              <!-- Reference levels, as on the EA's own gauge page -->
              <v-row dense class="mb-2">
                <v-col v-if="hasTypicalRange(gauge)" cols="6" sm="3">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Typical range</div>
                    <div class="text-body-medium font-weight-medium">{{ fmtLevel(gauge.metadata.typicalRangeLow) }} – {{ fmtLevel(gauge.metadata.typicalRangeHigh) }}</div>
                    <div class="text-body-small text-medium-emphasis">{{ rangePosition(gauge) }}</div>
                  </div>
                </v-col>
                <v-col v-if="gauge.metadata?.maxOnRecord" cols="6" sm="3">
                  <div class="gauge-stat" data-testid="record-high">
                    <div class="text-body-small text-medium-emphasis">Highest on record</div>
                    <div class="text-body-medium font-weight-medium">{{ fmtLevel(gauge.metadata.maxOnRecord) }}</div>
                    <div v-if="gauge.metadata.maxOnRecordDate" class="text-body-small text-medium-emphasis">{{ formatDate(gauge.metadata.maxOnRecordDate) }}</div>
                    <div class="text-body-small text-medium-emphasis">{{ recordGap(gauge) }}</div>
                  </div>
                </v-col>
                <v-col v-if="gauge.metadata?.minOnRecord" cols="6" sm="3">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Lowest on record</div>
                    <div class="text-body-medium font-weight-medium">{{ fmtLevel(gauge.metadata.minOnRecord) }}</div>
                    <div v-if="gauge.metadata.minOnRecordDate" class="text-body-small text-medium-emphasis">{{ formatDate(gauge.metadata.minOnRecordDate) }}</div>
                  </div>
                </v-col>
                <v-col v-if="gauge.statistics?.level" cols="6" sm="3">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Usual for {{ monthName(gauge.statistics.level.month) }}</div>
                    <div class="text-body-medium font-weight-medium">{{ fmtLevel(gauge.statistics.level.month_median) }}</div>
                    <div class="text-body-small text-medium-emphasis">median</div>
                  </div>
                </v-col>
              </v-row>

              <div style="height: 250px;">
                <Line
                  :id="`river-level-chart-${index}`"
                  :options="riverChartOptions[index]"
                  :data="riverChartData[index]"
                  :plugins="[rangeLabelPlugin]"
                />
              </div>

              <v-divider class="my-4" />

              <GaugeDistribution
                v-if="gauge.statistics?.level"
                :context="gauge.statistics.level"
                :period-start="gauge.statistics.period_start"
                :period-end="gauge.statistics.period_end"
                unit="m"
                kind="level"
                noun="readings"
                sample-description="15-minute river levels"
                title="How today's level compares"
                :trend="gauge.trend"
                :typical-range="hasTypicalRange(gauge) ? [gauge.metadata.typicalRangeLow, gauge.metadata.typicalRangeHigh] : null"
                :color="riverColor(index)"
                :chart-id="`river-distribution-${index}`"
              />
              <div v-else class="text-body-small text-medium-emphasis">
                {{ noComparisonText(gauge) }}
              </div>
            </v-card-text>
            <v-card-actions>
              <v-btn block variant="tonal" :href="gauge.source_url || `https://check-for-flooding.service.gov.uk/station/${gauge.rloi_id}`" target="_blank" :prepend-icon="mdiOpenInNew">
                {{ gaugeLinkText(gauge) }}
              </v-btn>
            </v-card-actions>
          </v-card>
        </v-col>

        <v-col v-if="pendingGauges.length > 0" cols="12">
          <!-- Gauges whose readings the Environment Agency is still preparing -->
          <v-card
            v-for="gauge in pendingGauges"
            :key="`pending-${gauge.type}-${gauge.ref}`"
            class="mb-4 rounded-lg"
            elevation="1"
            :data-testid="`pending-gauge-${gauge.ref}`"
          >
            <v-card-title class="text-body-large font-weight-bold">{{ gauge.name }}</v-card-title>
            <v-card-subtitle>{{ gauge.type === 'river' ? 'River level' : 'Rainfall' }} &middot; {{ sourceName(gauge.source) }}</v-card-subtitle>
            <v-card-text>
              <template v-if="gaugeRetriesLeft > 0">
                <v-progress-linear indeterminate height="2" class="mb-2" />
                <span class="text-body-small text-medium-emphasis">
                  {{ sourceSubject(gauge.source) }} is still preparing this gauge's readings. They'll appear here in a moment.
                </span>
              </template>
              <span v-else class="text-body-small text-medium-emphasis">
                {{ sourceSubject(gauge.source) }} hasn't sent this gauge's readings yet. Try again in a few minutes.
              </span>
            </v-card-text>
          </v-card>
        </v-col>

        <v-col v-if="weatherData.rain_gauges && weatherData.rain_gauges.length > 0" cols="12">
          <!-- Rain Gauge Charts (One per gauge) -->
          <v-card v-for="(gauge, index) in weatherData.rain_gauges" :key="`rain-${gauge.station_id}`" class="mb-4 rounded-lg" elevation="1" :data-testid="`rain-gauge-${gauge.station_id}`">
            <v-card-title class="text-body-large font-weight-bold d-flex justify-space-between align-center">
              <div>
                {{ gauge.name }}
                <span class="text-body-small text-medium-emphasis ml-2">Last 24h</span>
              </div>
            </v-card-title>
            <v-card-text>
              <v-row v-if="gauge.totals" dense class="mb-2">
                <v-col cols="12" sm="4">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Now</div>
                    <div class="d-flex align-center">
                      <v-icon :icon="getTrendIcon(describeRainNow(gauge.totals)?.trend)" size="small" :color="getTrendColor(describeRainNow(gauge.totals)?.trend)" class="mr-1" />
                      <span class="text-body-medium font-weight-medium">{{ describeRainNow(gauge.totals)?.label }}</span>
                    </div>
                    <div class="text-body-small text-medium-emphasis">{{ gauge.totals.last_hour_mm }} mm in the last hour</div>
                  </div>
                </v-col>
                <v-col cols="6" sm="4">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Last 24 hours</div>
                    <div class="text-body-medium font-weight-medium">{{ gauge.totals.last_24h_mm }} mm</div>
                    <v-chip v-if="rainBand(gauge, 'daily')" size="x-small" :color="rainBand(gauge, 'daily').color" label class="mt-1">{{ rainBand(gauge, 'daily').label }}</v-chip>
                  </div>
                </v-col>
                <v-col cols="6" sm="4">
                  <div class="gauge-stat">
                    <div class="text-body-small text-medium-emphasis">Last 7 days</div>
                    <div class="text-body-medium font-weight-medium">{{ gauge.totals.last_7d_mm ?? '—' }} mm</div>
                    <v-chip v-if="rainBand(gauge, 'weekly')" size="x-small" :color="rainBand(gauge, 'weekly').color" label class="mt-1">{{ rainBand(gauge, 'weekly').label }}</v-chip>
                  </div>
                </v-col>
              </v-row>

              <div style="height: 250px;">
                <Bar
                  :id="`rain-gauge-chart-${index}`"
                  :options="rainGaugeChartOptions"
                  :data="getRainGaugeChartData(gauge, index)"
                />
              </div>

              <v-divider class="my-4" />

              <GaugeDistribution
                v-if="rainContext(gauge)"
                :context="rainContext(gauge)"
                :period-start="gauge.statistics.period_start"
                :period-end="gauge.statistics.period_end"
                unit="mm"
                kind="rain"
                :noun="rainSeries(gauge) === 'weekly' ? 'weeks' : 'days'"
                :sample-description="rainSeries(gauge) === 'weekly' ? 'rolling 7-day totals' : 'daily totals'"
                :title="rainSeries(gauge) === 'weekly' ? 'How the last 7 days compare' : 'How the last 24 hours compare'"
                :value-label="rainSeries(gauge) === 'weekly' ? '7 days' : '24 h'"
                :trend="describeRainNow(gauge.totals)?.trend"
                color="#1E88E5"
                :chart-id="`rain-distribution-${index}`"
              >
                <template #actions>
                  <v-btn-toggle
                    :model-value="rainSeries(gauge)"
                    density="compact"
                    variant="outlined"
                    divided
                    mandatory
                    @update:model-value="v => rainSeriesChoice[gauge.station_id] = v"
                  >
                    <v-btn value="daily" size="small">24 hours</v-btn>
                    <v-btn value="weekly" size="small" :disabled="!gauge.statistics?.weekly">7 days</v-btn>
                  </v-btn-toggle>
                </template>
              </GaugeDistribution>
              <div v-else class="text-body-small text-medium-emphasis">
                {{ noComparisonText(gauge) }}
              </div>
            </v-card-text>
            <v-card-actions>
              <v-btn block variant="tonal" :href="gauge.source_url || `https://check-for-flooding.service.gov.uk/rainfall-station/${gauge.station_id}`" target="_blank" :prepend-icon="mdiOpenInNew">
                {{ gaugeLinkText(gauge) }}
              </v-btn>
            </v-card-actions>
          </v-card>
        </v-col>

        <v-col cols="12">
          <v-card class="mb-4 rounded-lg" elevation="1">
            <v-card-title class="text-body-large font-weight-bold">External Resources</v-card-title>
            <v-list density="compact">
              <!-- Built from the entrance coordinates, which only approved club members receive. -->
              <v-list-item
                v-if="location.lat"
                :prepend-icon="mdiWeatherWindy" 
                title="Windy.com - Rain Accumulation"
                subtitle="View detailed rain accumulation maps"
                :href="`https://www.windy.com/-Rain-accumulation-rainAccu?rainAccu,${location.lat},${location.lng},8`"
                target="_blank"
              />
              <v-list-item 
                :prepend-icon="mdiWeatherCloudyClock" 
                title="Met Office"
                subtitle="UK Weather Forecast"
                :href="`https://www.metoffice.gov.uk/`"
                target="_blank"
              />
            </v-list>
          </v-card>
        </v-col>
      </v-row>
    </div>

    <v-alert v-else type="info" variant="tonal" class="ma-4">
      No weather data available for this location.
    </v-alert>
  </v-container>
</template>

<script setup>
import { mdiArrowBottomRight, mdiArrowTopRight, mdiMapMarker, mdiMinus, mdiOpenInNew, mdiWeatherCloudy, mdiWeatherCloudyClock, mdiWeatherFog, mdiWeatherLightning, mdiWeatherNight, mdiWeatherNightPartlyCloudy, mdiWeatherPartlyCloudy, mdiWeatherRainy, mdiWeatherSnowy, mdiWeatherSnowyRainy, mdiWeatherSunny, mdiWeatherTornado, mdiWeatherWindy } from '@mdi/js'

import { ref, reactive, onMounted, onBeforeUnmount, computed } from 'vue'
import { Bar, Line } from 'vue-chartjs'
import { Chart as ChartJS, Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale, PointElement, LineElement, Filler, TimeScale } from 'chart.js'
import 'chartjs-adapter-moment'
import moment from 'moment'
import { api } from '@/plugins/api'
import GaugeDistribution from '@/components/GaugeDistribution.vue'
import { describeChange, describeRainNow, monthName, percentileBand } from '@/utilities/gaugeStats'

ChartJS.register(Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale, PointElement, LineElement, Filler, TimeScale)

const props = defineProps({
  caveId: {
    type: [String, Number],
    required: true
  }
})

const loading = ref(true)
const error = ref(null)
const weatherData = ref(null)
const historicData = ref(null)
const location = ref({ lat: 0, lng: 0 })
const caveName = ref('')

// The Environment Agency can take longer to build a gauge's first answer than
// the API waits for, but has it ready moments later. Gauges it's still
// preparing come back as pending_gauges, and are asked for again quietly.
const GAUGE_RETRY_DELAY_MS = 15000
const GAUGE_RETRIES = 3
const gaugeRetriesLeft = ref(GAUGE_RETRIES)
let gaugeRetryTimer = null
const pendingGauges = computed(() => weatherData.value?.pending_gauges || [])

// EA gauges carry no source; Welsh river gauges come from NRW, cave sensors from ThingSpeak.
const SOURCE_NAMES = { nrw: 'Natural Resources Wales', thingspeak: 'ThingSpeak' }
const sourceName = source => SOURCE_NAMES[source] || 'Environment Agency'
const sourceSubject = source => SOURCE_NAMES[source] || 'The Environment Agency'
const gaugeLinkText = gauge => gauge.source === 'thingspeak' ? 'View Sensor Data' : 'View Official Gauge Data'
const noComparisonText = gauge => !gauge.source || gauge.source === 'ea'
  ? "No comparison with this gauge's history yet. It's built weekly from the Environment Agency archive, which doesn't hold every gauge."
  : "No comparison with this gauge's history: there's no archive of its readings to build one from."


// Draws a dashed vertical line at the current time, lightly shades the
// forecast region to its right, and labels it "Now".
const nowLinePlugin = {
  id: 'nowLine',
  afterDatasetsDraw(chart) {
    const xScale = chart.scales.x
    const area = chart.chartArea
    if (!xScale || !area) return

    const px = xScale.getPixelForValue(Date.now())
    if (px < area.left || px > area.right) return

    const ctx = chart.ctx
    ctx.save()
    ctx.fillStyle = 'rgba(96, 125, 139, 0.07)'
    ctx.fillRect(px, area.top, area.right - px, area.bottom - area.top)
    ctx.strokeStyle = 'rgba(55, 71, 79, 0.65)'
    ctx.lineWidth = 1
    ctx.setLineDash([4, 4])
    ctx.beginPath()
    ctx.moveTo(px, area.top)
    ctx.lineTo(px, area.bottom)
    ctx.stroke()
    ctx.setLineDash([])
    ctx.font = '500 11px sans-serif'
    ctx.textAlign = 'center'
    ctx.fillStyle = '#37474F'
    ctx.fillText('Now', px, area.top - 6)
    ctx.restore()
  }
}

const combinedChartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  layout: { padding: { top: 18 } },
  plugins: {
    legend: {
      display: true,
      position: 'bottom',
      labels: {
        usePointStyle: true,
        pointStyle: 'line',
        // With usePointStyle, Chart.js builds legend styles from data point 0,
        // which has no borderDash — re-apply each dataset's dash pattern so
        // the forecast/probability markers render dashed like their lines.
        generateLabels: chart => {
          const labels = ChartJS.defaults.plugins.legend.labels.generateLabels(chart)
          labels.forEach(label => {
            label.lineDash = chart.data.datasets[label.datasetIndex].borderDash || []
            label.lineWidth = 2
          })
          return labels
        }
      }
    },
    tooltip: {
      callbacks: {
        title: items => moment(items[0].parsed.x).format('ddd D MMM HH:mm'),
        label: context => {
          const name = context.dataset.label.replace(/ \(.*\)$/, '')
          const unit = context.dataset.yAxisID === 'y1' ? '%' : ' mm/h'
          return `${name}: ${Math.round(context.parsed.y * 100) / 100}${unit}`
        }
      }
    }
  },
  scales: {
    x: {
      type: 'time',
      time: {
        unit: 'day',
        displayFormats: { day: 'ddd D' }
      }
    },
    y: {
      beginAtZero: true,
      title: { display: true, text: 'Rainfall (mm/h)' }
    },
    y1: {
      type: 'linear',
      position: 'right',
      min: 0,
      max: 100,
      grid: { drawOnChartArea: false },
      ticks: { callback: value => value + '%' }
    }
  },
  interaction: {
    mode: 'nearest',
    axis: 'x',
    intersect: false
  }
}

const combinedChartData = computed(() => {
  const nowMs = Date.now()

  // Observed: hourly readings for the last 7 days plus today so far.
  const observed = []
  if (historicData.value) {
    const dates = Object.keys(historicData.value).sort()
    for (const date of dates) {
      for (const hour of historicData.value[date].hourly || []) {
        const t = hour.time * 1000
        if (t <= nowMs) observed.push({ x: t, y: hour.precipIntensity || 0 })
      }
    }
    observed.sort((a, b) => a.x - b.x)
  }

  // Forecast: the next 48 hours from now.
  const horizonMs = nowMs + 48 * 3600 * 1000
  const forecastHours = (weatherData.value?.hourly?.data || [])
    .filter(h => h.time * 1000 > nowMs - 3600 * 1000 && h.time * 1000 <= horizonMs)
  const forecast = forecastHours.map(h => ({ x: h.time * 1000, y: h.precipIntensity || 0 }))
  const probability = forecastHours.map(h => ({ x: h.time * 1000, y: Math.round((h.precipProbability || 0) * 100) }))

  // Bridge the gap so the observed and forecast lines join at "now".
  if (observed.length && forecast.length && forecast[0].x > observed[observed.length - 1].x) {
    forecast.unshift(observed[observed.length - 1])
  }

  return {
    datasets: [
      {
        label: 'Observed (mm/h)',
        data: observed,
        borderColor: '#1E88E5',
        backgroundColor: 'rgba(30, 136, 229, 0.25)',
        fill: true,
        pointRadius: 0,
        borderWidth: 1.5,
        tension: 0.3,
        yAxisID: 'y'
      },
      {
        label: 'Forecast (mm/h)',
        data: forecast,
        borderColor: '#42A5F5',
        backgroundColor: 'rgba(66, 165, 245, 0.13)',
        borderDash: [6, 4],
        fill: true,
        pointRadius: 0,
        borderWidth: 1.5,
        tension: 0.3,
        yAxisID: 'y'
      },
      {
        label: 'Chance of rain (%)',
        data: probability,
        borderColor: 'rgba(120, 120, 120, 0.5)',
        borderDash: [2, 3],
        fill: false,
        pointRadius: 0,
        borderWidth: 1.2,
        tension: 0.3,
        yAxisID: 'y1'
      }
    ]
  }
})


const rainGaugeChartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false },
    tooltip: {
      mode: 'index',
      intersect: false,
    }
  },
  scales: {
    x: {
      type: 'time',
      time: {
        unit: 'hour',
        displayFormats: {
          hour: 'HH:mm'
        }
      },
      title: {
        display: false,
      }
    },
    y: {
      beginAtZero: true,
      title: { display: true, text: 'Rainfall (mm)' }
    }
  },
  interaction: {
    mode: 'nearest',
    axis: 'x',
    intersect: false
  }
}

const getRainGaugeChartData = (gauge, index) => {
  const sortedReadings = [...gauge.readings].sort((a, b) => new Date(a.dateTime) - new Date(b.dateTime))
  const color = '#2196F3' // Blue for rain

  return {
    datasets: [{
      label: 'Rainfall',
      backgroundColor: color,
      borderColor: color,
      borderWidth: 1,
      data: sortedReadings.map(r => ({ x: r.dateTime, y: r.value })),
    }]
  }
}

const RIVER_COLORS = ['#4CAF50', '#FF9800', '#F44336']
const riverColor = index => RIVER_COLORS[index % RIVER_COLORS.length]

const fmtLevel = value => (value === null || value === undefined ? '—' : `${Number(value).toFixed(2)} m`)
const formatDate = value => moment(value).format('D MMM YYYY')
const formatReadingTime = value => (value ? moment(value).format('HH:mm ddd D MMM') : '')
const hasTypicalRange = gauge => gauge.metadata?.typicalRangeLow != null && gauge.metadata?.typicalRangeHigh != null

const stateLabel = state => ({ High: 'Above typical range', Low: 'Below typical range', Normal: 'Within typical range' }[state] || state)

// Where a level sits relative to the EA typical range, in words.
const describeAgainstRange = (gauge, value) => {
  if (!hasTypicalRange(gauge) || value === null || value === undefined) return ''
  const { typicalRangeLow: low, typicalRangeHigh: high } = gauge.metadata
  const cm = v => `${Math.round(Math.abs(v) * 100)} cm`
  if (value > high) return `${cm(value - high)} above the typical high`
  if (value < low) return `${cm(low - value)} below the typical low`
  return 'Within the typical range'
}
const rangePosition = gauge => describeAgainstRange(gauge, gauge.latest_value)

// How far today's level is from the highest on record.
const recordGap = gauge => {
  const record = gauge.metadata?.maxOnRecord
  if (record === null || record === undefined || gauge.latest_value === null || gauge.latest_value === undefined) return ''
  const gap = Math.round((record - gauge.latest_value) * 100)
  if (gap <= 0) return 'At or above the record now'
  return `${gap} cm above today's level`
}

const buildRiverChartOptions = gauge => ({
  responsive: true,
  maintainAspectRatio: false,
  layout: { padding: { right: 4 } },
  plugins: {
    legend: { display: false },
    tooltip: {
      mode: 'index',
      intersect: false,
      // Level first, then the typical high above the typical low.
      itemSort: (a, b) => a.datasetIndex - b.datasetIndex,
      callbacks: {
        title: items => moment(items[0].parsed.x).format('ddd D MMM HH:mm'),
        label: item => `${item.dataset.label}: ${fmtLevel(item.parsed.y)}`,
        footer: items => {
          const level = items.find(i => i.datasetIndex === 0)
          const lines = []
          if (level) lines.push(describeAgainstRange(gauge, level.parsed.y))
          if (gauge.metadata?.maxOnRecord) {
            const date = gauge.metadata.maxOnRecordDate ? ` (${formatDate(gauge.metadata.maxOnRecordDate)})` : ''
            lines.push(`Highest on record: ${fmtLevel(gauge.metadata.maxOnRecord)}${date}`)
          }
          return lines.filter(Boolean)
        }
      }
    },
    rangeLabels: hasTypicalRange(gauge)
      ? { high: gauge.metadata.typicalRangeHigh, low: gauge.metadata.typicalRangeLow }
      : null
  },
  scales: {
    x: {
      type: 'time',
      time: {
        unit: 'hour',
        displayFormats: {
          hour: 'HH:mm'
        }
      },
      title: {
        display: false,
      }
    },
    y: {
      beginAtZero: false,
      title: { display: true, text: 'Level (m)' }
    }
  },
  interaction: {
    mode: 'index',
    axis: 'x',
    intersect: false
  }
})

const getRiverLevelChartData = (gauge, index) => {
  const sortedReadings = [...gauge.reading].sort((a, b) => new Date(a.dateTime) - new Date(b.dateTime))
  const color = riverColor(index)
  const datasets = []

  // Main Gauge Line
  datasets.push({
    label: 'Level',
    borderColor: color,
    backgroundColor: color,
    data: sortedReadings.map(r => ({ x: r.dateTime, y: r.value })),
    pointRadius: 0,
    pointHoverRadius: 4,
    borderWidth: 2,
    tension: 0.1,
    order: 1 // Draw on top
  })

  // The EA typical range, with a point at every reading so hovering anywhere
  // on the chart shows the typical high and low alongside the level.
  if (hasTypicalRange(gauge) && sortedReadings.length > 0) {
    const { typicalRangeHigh: high, typicalRangeLow: low } = gauge.metadata

    datasets.push({
      label: 'Typical high',
      data: sortedReadings.map(r => ({ x: r.dateTime, y: high })),
      borderColor: hexToRgba(color, 0.8),
      borderDash: [5, 5],
      borderWidth: 1,
      backgroundColor: hexToRgba(color, 0.1),
      pointRadius: 0,
      pointHoverRadius: 0,
      fill: '+1',
      order: 3
    })

    datasets.push({
      label: 'Typical low',
      data: sortedReadings.map(r => ({ x: r.dateTime, y: low })),
      borderColor: hexToRgba(color, 0.8),
      borderDash: [5, 5],
      borderWidth: 1,
      pointRadius: 0,
      pointHoverRadius: 0,
      fill: false,
      order: 2
    })
  }

  return { datasets }
}

const riverChartData = computed(() => (weatherData.value?.river_levels || []).map((g, i) => getRiverLevelChartData(g, i)))
const riverChartOptions = computed(() => (weatherData.value?.river_levels || []).map(buildRiverChartOptions))

// Labels the dashed typical-range lines at the right-hand end of the chart.
const rangeLabelPlugin = {
  id: 'rangeLabels',
  afterDatasetsDraw(chart, _args, opts) {
    if (!opts || opts.high === undefined) return
    const y = chart.scales.y
    const area = chart.chartArea
    if (!y || !area) return
    const ctx = chart.ctx
    ctx.save()
    ctx.font = '500 11px sans-serif'
    ctx.textAlign = 'right'
    ctx.fillStyle = 'rgba(55, 71, 79, 0.85)'
    // Both sit just above their line, so the low label stays clear of the axis.
    ctx.textBaseline = 'bottom'
    const draw = (value, text) => {
      const py = y.getPixelForValue(value)
      if (py < area.top + 12 || py > area.bottom) return
      ctx.fillText(text, area.right - 4, py - 3)
    }
    draw(opts.high, `Typical high ${fmtLevel(opts.high)}`)
    draw(opts.low, `Typical low ${fmtLevel(opts.low)}`)
    ctx.restore()
  }
}

// Which rain distribution each gauge shows: the last 24 hours or 7 days.
const rainSeriesChoice = reactive({})
const rainSeries = gauge => rainSeriesChoice[gauge.station_id] || 'daily'
const rainContext = gauge => gauge.statistics?.[rainSeries(gauge)] || gauge.statistics?.daily || null
const rainBand = (gauge, series) => {
  const context = gauge.statistics?.[series]
  if (!context || context.value === null || context.value === undefined) return null
  if (context.value === 0) return { label: 'Dry', color: 'grey' }
  return percentileBand(context.percentile, 'rain')
}

const hexToRgba = (hex, alpha) => {
  const r = parseInt(hex.slice(1, 3), 16)
  const g = parseInt(hex.slice(3, 5), 16)
  const b = parseInt(hex.slice(5, 7), 16)
  return `rgba(${r}, ${g}, ${b}, ${alpha})`
}

const fetchWeatherData = async () => {
  loading.value = true
  error.value = null

  try {
    // Fetch current and forecast
    const forecastResponse = await api.get(`/api/caves/${props.caveId}/weather/forecast`)
    weatherData.value = forecastResponse.data.data

    if (weatherData.value) {
      location.value = {
        lat: weatherData.value.latitude,
        lng: weatherData.value.longitude
      }
      caveName.value = weatherData.value.cave_name
    }

    fetchHistoricData()
    scheduleGaugeRetry()

  } catch (err) {
    console.error('Error fetching weather:', err)
    error.value = 'Failed to load weather data'
  } finally {
    loading.value = false
  }
}

const scheduleGaugeRetry = () => {
  clearTimeout(gaugeRetryTimer)
  if (!pendingGauges.value.length || gaugeRetriesLeft.value <= 0) return
  gaugeRetryTimer = setTimeout(retryPendingGauges, GAUGE_RETRY_DELAY_MS)
}

const retryPendingGauges = async () => {
  gaugeRetriesLeft.value -= 1
  try {
    const response = await api.get(`/api/caves/${props.caveId}/weather/forecast`)
    const fresh = response.data.data
    if (fresh) {
      weatherData.value = {
        ...weatherData.value,
        river_levels: fresh.river_levels,
        rain_gauges: fresh.rain_gauges,
        pending_gauges: fresh.pending_gauges || [],
      }
    }
  } catch (e) {
    // Keep what's shown; the next retry may do better.
    console.error('Failed to refresh gauges', e)
  }
  scheduleGaugeRetry()
}

onBeforeUnmount(() => clearTimeout(gaugeRetryTimer))

const fetchHistoricData = async () => {
  try {
    const response = await api.get(`/api/caves/${props.caveId}/weather/historic`)
    historicData.value = response.data.data
  } catch (e) {
    console.error("Failed to fetch historic weather", e)
  }
}


const getWeatherIcon = (icon) => {
  const iconMap = {
    'clear-day': mdiWeatherSunny,
    'clear-night': mdiWeatherNight,
    'rain': mdiWeatherRainy,
    'snow': mdiWeatherSnowy,
    'sleet': mdiWeatherSnowyRainy,
    'wind': mdiWeatherWindy,
    'fog': mdiWeatherFog,
    'cloudy': mdiWeatherCloudy,
    'partly-cloudy-day': mdiWeatherPartlyCloudy,
    'partly-cloudy-night': mdiWeatherNightPartlyCloudy,
    'thunderstorm': mdiWeatherLightning,
    'tornado': mdiWeatherTornado,
  }
  return iconMap[icon] || mdiWeatherCloudy
}

onMounted(() => {
  fetchWeatherData()
})

const getStateColor = (state) => {
  switch (state) {
    case 'Low': return 'orange'
    case 'High': return 'red'
    default: return 'success'
  }
}

const getTrendIcon = (trend) => {
  switch (trend) {
    case 'Rising': return mdiArrowTopRight
    case 'Falling': return mdiArrowBottomRight
    default: return mdiMinus
  }
}

const getTrendColor = (trend) => {
  switch (trend) {
    case 'Rising': return 'red'
    case 'Falling': return 'green'
    default: return 'grey'
  }
}
</script>


<style scoped>
.gauge-stat {
  height: 100%;
  padding: 8px 10px;
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.04);
}
</style>
