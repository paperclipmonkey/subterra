<template>
  <v-container class="usage-dashboard">
    <div class="d-flex flex-wrap align-center mb-2" style="gap: 12px;">
      <v-icon color="primary" size="32" :icon="mdiChartLine" />
      <h2 class="text-headline-large font-weight-bold mr-auto">Usage</h2>
      <v-btn-toggle v-model="days" mandatory density="comfortable" color="primary" variant="outlined">
        <v-btn v-for="range in ranges" :key="range.value" :value="range.value" class="text-none">
          {{ range.label }}
        </v-btn>
      </v-btn-toggle>
    </div>
    <p class="text-body-medium text-grey-darken-1 mb-6 d-flex align-start" style="gap: 6px;">
      <v-icon size="18" :icon="mdiShieldLockOutline" class="mt-1" />
      <span>
        Active users are counted with anonymous tokens that expire at the end of each day, week and month,
        so no record is kept of who used Subterra or when. Platform admins aren't counted.
        <template v-if="usage?.tracking_since">Counting since {{ formatDate(usage.tracking_since) }}.</template>
      </span>
    </p>

    <v-alert v-if="usageError || popularError" type="error" closable class="mb-4">
      {{ usageError || popularError }}
    </v-alert>

    <v-row class="mb-2">
      <v-col v-for="tile in activeTiles" :key="tile.label" cols="12" sm="4">
        <v-card variant="outlined" class="h-100" :loading="usageLoading">
          <v-card-text>
            <div class="text-label-large text-grey-darken-1">{{ tile.label }}</div>
            <div class="text-display-small font-weight-bold my-1" data-test="active-users">{{ formatNumber(tile.current) }}</div>
            <div class="text-body-small text-grey-darken-1">{{ tile.previousLabel }}: {{ formatNumber(tile.previous) }}</div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <v-row>
      <v-col cols="12" lg="8">
        <v-card variant="outlined" class="h-100" :loading="usageLoading">
          <v-card-title class="text-title-medium">Daily active users</v-card-title>
          <v-card-text>
            <div v-if="!usageLoading && !hasTracking" class="empty-chart text-body-medium text-grey-darken-1">
              No active users recorded yet — this fills in as people use the platform.
            </div>
            <div v-else class="chart-container">
              <Line :data="dailyActiveChart" :options="countChartOptions" />
            </div>
          </v-card-text>
        </v-card>
      </v-col>
      <v-col cols="12" lg="4">
        <v-card variant="outlined" class="h-100" :loading="usageLoading">
          <v-card-title class="text-title-medium">Monthly active users</v-card-title>
          <v-card-text>
            <div v-if="!usageLoading && !hasTracking" class="empty-chart text-body-medium text-grey-darken-1">
              Nothing to show yet.
            </div>
            <div v-else class="chart-container">
              <Bar :data="monthlyActiveChart" :options="barChartOptions" />
            </div>
          </v-card-text>
        </v-card>
      </v-col>

      <v-col cols="12">
        <v-card variant="outlined" :loading="usageLoading">
          <v-card-title class="text-title-medium">New sign-ups and trips logged</v-card-title>
          <v-card-text>
            <div class="chart-container">
              <Line :data="growthChart" :options="growthChartOptions" />
            </div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <h3 class="text-title-large font-weight-bold mt-8 mb-1">Activity</h3>
    <p class="text-body-medium text-grey-darken-1 mb-4">
      {{ rangeLabel }}, compared with the {{ rangeLabel.toLowerCase().replace('last ', '') }} before.
    </p>
    <v-row>
      <v-col v-for="item in usage?.activity ?? []" :key="item.key" cols="6" sm="4" md="3">
        <v-card variant="outlined" class="h-100" :data-test="`activity-${item.key}`">
          <v-card-text>
            <div class="text-label-large text-grey-darken-1">{{ item.label }}</div>
            <div class="text-headline-medium font-weight-bold my-1">{{ formatNumber(item.current) }}</div>
            <div class="d-flex align-center text-body-small" :class="trendClass(item)">
              <v-icon size="16" :icon="trendIcon(item)" class="mr-1" />
              {{ trendText(item) }}
            </div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <div v-if="usage?.totals" class="d-flex flex-wrap mt-6" style="gap: 8px;">
      <v-chip v-for="total in totals" :key="total.label" variant="tonal" size="small">
        <strong class="mr-1">{{ formatNumber(total.value) }}</strong> {{ total.label }}
      </v-chip>
    </div>

    <h3 class="text-title-large font-weight-bold mt-8 mb-1">Clubs</h3>
    <p class="text-body-medium text-grey-darken-1 mb-4">
      Active members are counted this calendar month; the other columns cover the {{ rangeLabel.toLowerCase() }}.
      Counts of 1 or 2 active members show as &ldquo;&lt;3&rdquo; so a small club can't reveal who's been on.
    </p>
    <v-alert v-if="clubsError" type="error" closable class="mb-4">{{ clubsError }}</v-alert>
    <v-card variant="outlined">
      <v-data-table
        :headers="clubHeaders"
        :items="clubs"
        :loading="clubsLoading"
        :custom-key-sort="{ active_members: compareWithheld, active_members_last_month: compareWithheld }"
        :items-per-page="10"
        mobile-breakpoint="sm"
        item-value="id"
        density="comfortable"
        no-data-text="No active clubs yet."
        data-test="clubs-table"
      >
        <template #item.name="{ item }">
          <router-link :to="`/club/${item.slug}`" class="club-link">{{ item.name }}</router-link>
        </template>
        <template #item.active_members="{ item }">{{ formatWithheld(item.active_members) }}</template>
        <template #item.active_members_last_month="{ item }">{{ formatWithheld(item.active_members_last_month) }}</template>
      </v-data-table>
    </v-card>

    <h3 class="text-title-large font-weight-bold mt-8 mb-1">Most viewed</h3>
    <p class="text-body-medium text-grey-darken-1 mb-4">Caves, trips, clubs, collections and pages with the most views in the last 30 days.</p>
    <v-card variant="outlined" :loading="popularLoading">
      <v-card-text v-if="!popularLoading && popular.length === 0" class="text-body-medium text-grey-darken-1">
        No views recorded in the last 30 days.
      </v-card-text>
      <v-list v-else lines="one" class="py-0">
        <v-list-item
          v-for="(record, index) in popular"
          :key="`${record.type}-${record.id}`"
          :to="recordLink(record)"
          class="popular-record"
        >
          <template #prepend>
            <span class="rank text-grey-darken-1 mr-3">{{ index + 1 }}</span>
          </template>
          <v-list-item-title>{{ record.name }}</v-list-item-title>
          <v-list-item-subtitle>{{ record.type }}</v-list-item-subtitle>
          <template #append>
            <svg class="sparkline mr-4 d-none d-sm-block" viewBox="0 0 120 28" preserveAspectRatio="none" aria-hidden="true">
              <polyline :points="sparklinePoints(record.sparkline)" />
            </svg>
            <span class="text-body-medium font-weight-bold views">{{ formatNumber(record.total_interactions) }}</span>
          </template>
        </v-list-item>
      </v-list>
    </v-card>
  </v-container>
</template>

<script setup>
import { mdiChartLine, mdiShieldLockOutline, mdiArrowUp, mdiArrowDown, mdiMinus } from '@mdi/js'
import { ref, computed, watch, onMounted } from 'vue'
import { api } from '@/plugins/api'
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  PointElement,
  LineElement,
  BarElement,
  Filler,
  Tooltip,
  Legend
} from 'chart.js'
import { Line, Bar } from 'vue-chartjs'

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, BarElement, Filler, Tooltip, Legend)

const ranges = [
  { value: 30, label: '30 days' },
  { value: 90, label: '90 days' },
  { value: 365, label: '12 months' },
]

const COLORS = {
  active: '#2F6852',
  signups: '#257de0',
  trips: '#f47230',
  grid: 'rgba(30, 42, 36, 0.08)',
  tick: '#6b7570',
}

const days = ref(30)
const usage = ref(null)
const usageLoading = ref(false)
const usageError = ref(null)
const clubs = ref([])
const clubsLoading = ref(false)
const clubsError = ref(null)
const popular = ref([])
const popularLoading = ref(false)
const popularError = ref(null)

const rangeLabel = computed(() => (days.value === 365 ? 'Last 12 months' : `Last ${days.value} days`))
const hasTracking = computed(() => Boolean(usage.value?.tracking_since))

const activeTiles = computed(() => {
  const active = usage.value?.active_users ?? {}
  return [
    { label: 'Active today', previousLabel: 'Yesterday', ...(active.day ?? {}) },
    { label: 'Active this week', previousLabel: 'Last week', ...(active.week ?? {}) },
    { label: 'Active this month', previousLabel: 'Last month', ...(active.month ?? {}) },
  ]
})

const totals = computed(() => {
  const t = usage.value?.totals ?? {}
  return [
    { label: 'users', value: t.users },
    { label: 'trips', value: t.trips },
    { label: 'caves', value: t.caves },
    { label: 'cave systems', value: t.cave_systems },
    { label: 'clubs', value: t.clubs },
  ]
})

const shortDate = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
const formatDate = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' })
const formatNumber = (n) => (n ?? 0).toLocaleString()

const line = (label, data, color, extra = {}) => ({
  label,
  data,
  borderColor: color,
  backgroundColor: color,
  borderWidth: 2,
  pointRadius: 0,
  pointHoverRadius: 4,
  tension: 0.25,
  ...extra,
})

const dailyActiveChart = computed(() => ({
  labels: (usage.value?.labels ?? []).map(shortDate),
  datasets: [
    line('Active users', usage.value?.series.active_users ?? [], COLORS.active, {
      fill: 'origin',
      backgroundColor: 'rgba(47, 104, 82, 0.12)',
    }),
  ],
}))

const growthChart = computed(() => ({
  labels: (usage.value?.labels ?? []).map(shortDate),
  datasets: [
    line('New sign-ups', usage.value?.series.signups ?? [], COLORS.signups),
    line('Trips logged', usage.value?.series.trips ?? [], COLORS.trips),
  ],
}))

const monthlyActiveChart = computed(() => ({
  labels: (usage.value?.monthly_active_users ?? []).map((m) =>
    new Date(`${m.month}-01T00:00:00`).toLocaleDateString(undefined, { month: 'short' })
  ),
  datasets: [{
    label: 'Active users',
    data: (usage.value?.monthly_active_users ?? []).map((m) => m.total),
    backgroundColor: COLORS.active,
    borderRadius: 4,
    maxBarThickness: 28,
  }],
}))

const axes = {
  x: {
    grid: { display: false },
    ticks: { color: COLORS.tick, maxRotation: 0, autoSkipPadding: 16 },
  },
  y: {
    beginAtZero: true,
    grid: { color: COLORS.grid },
    border: { display: false },
    ticks: { color: COLORS.tick, precision: 0 },
  },
}

const countChartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  interaction: { mode: 'index', intersect: false },
  plugins: { legend: { display: false } },
  scales: axes,
}

const growthChartOptions = {
  ...countChartOptions,
  plugins: {
    legend: { display: true, position: 'top', align: 'start', labels: { boxWidth: 12, boxHeight: 12, color: '#1E2A24' } },
  },
}

const barChartOptions = { ...countChartOptions, interaction: { mode: 'index', intersect: true } }

const clubHeaders = computed(() => [
  { title: 'Club', key: 'name' },
  { title: 'Active this month', key: 'active_members', align: 'end' },
  { title: 'Last month', key: 'active_members_last_month', align: 'end' },
  { title: 'Members', key: 'members', align: 'end' },
  { title: 'New members', key: 'new_members', align: 'end' },
  { title: 'Trips logged', key: 'trips_logged', align: 'end' },
  { title: 'Page views', key: 'views', align: 'end' },
])

// null = 1 or 2 active members, withheld by the API
const formatWithheld = (n) => (n === null ? '<3' : formatNumber(n))
const compareWithheld = (a, b) => (a ?? 1.5) - (b ?? 1.5)

const change = (item) => item.current - item.previous
const trendIcon = (item) => (change(item) > 0 ? mdiArrowUp : change(item) < 0 ? mdiArrowDown : mdiMinus)
const trendClass = (item) => (change(item) > 0 ? 'text-success' : change(item) < 0 ? 'text-error' : 'text-grey-darken-1')
const trendText = (item) => {
  const diff = change(item)
  if (diff === 0) return `Same as before (${formatNumber(item.previous)})`
  return `${diff > 0 ? '+' : '−'}${formatNumber(Math.abs(diff))} vs ${formatNumber(item.previous)}`
}

const recordLink = (record) => {
  const base = { Cave: '/caves', Trip: '/trips', Club: '/club', Collection: '/collections', Page: '/pages' }[record.type]
  return base ? `${base}/${record.identifier}` : undefined
}

const sparklinePoints = (values = []) => {
  const max = Math.max(1, ...values)
  const step = values.length > 1 ? 120 / (values.length - 1) : 0
  return values.map((v, i) => `${(i * step).toFixed(1)},${(26 - (v / max) * 24).toFixed(1)}`).join(' ')
}

const errorMessage = (err, fallback) => err.response?.data?.message || err.message || fallback

const fetchUsage = async () => {
  usageLoading.value = true
  usageError.value = null
  try {
    usage.value = (await api.get('/api/admin/dashboard/usage', { params: { days: days.value } })).data
  } catch (err) {
    usageError.value = errorMessage(err, 'Failed to load usage metrics')
  } finally {
    usageLoading.value = false
  }
}

const fetchClubs = async () => {
  clubsLoading.value = true
  clubsError.value = null
  try {
    clubs.value = (await api.get('/api/admin/dashboard/clubs', { params: { days: days.value } })).data.data ?? []
  } catch (err) {
    clubsError.value = errorMessage(err, 'Failed to load club metrics')
  } finally {
    clubsLoading.value = false
  }
}

const fetchPopular = async () => {
  popularLoading.value = true
  popularError.value = null
  try {
    popular.value = (await api.get('/api/admin/dashboard/popular-records')).data.data ?? []
  } catch (err) {
    popularError.value = errorMessage(err, 'Failed to load popular records')
  } finally {
    popularLoading.value = false
  }
}

watch(days, () => {
  fetchUsage()
  fetchClubs()
})

onMounted(() => {
  fetchUsage()
  fetchClubs()
  fetchPopular()
})
</script>

<style scoped>
.chart-container {
  height: 280px;
  position: relative;
}

.empty-chart {
  height: 280px;
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
}

.rank {
  min-width: 1.5em;
  font-variant-numeric: tabular-nums;
}

.views {
  min-width: 3em;
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.club-link {
  color: inherit;
  font-weight: 500;
}

.sparkline {
  width: 120px;
  height: 28px;
}

.sparkline polyline {
  fill: none;
  stroke: #2F6852;
  stroke-width: 1.5;
  vector-effect: non-scaling-stroke;
}
</style>
