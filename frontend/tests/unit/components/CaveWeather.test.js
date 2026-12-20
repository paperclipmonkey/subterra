import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const apiMock = { get: vi.fn() }
vi.mock('@/plugins/api', () => ({ api: apiMock }))

vi.mock('chart.js', () => ({
  Chart: { register: vi.fn() },
  Title: {}, Tooltip: {}, Legend: {}, BarElement: {}, CategoryScale: {}, LinearScale: {},
  PointElement: {}, LineElement: {}, Filler: {}, TimeScale: {},
}))
vi.mock('chartjs-adapter-moment', () => ({}))
vi.mock('vue-chartjs', () => ({
  Bar: { name: 'Bar', template: '<div class="mock-bar" />', props: ['data', 'options', 'plugins'] },
  Line: { name: 'Line', template: '<div class="mock-line" />', props: ['data', 'options', 'plugins'] },
}))

const { default: CaveWeather } = await import('@/components/CaveWeather.vue')

const slot = { template: '<div><slot /><slot name="append" /></div>' }
const stubs = Object.fromEntries([
  'v-alert', 'v-btn', 'v-btn-toggle', 'v-card', 'v-card-actions', 'v-card-subtitle', 'v-card-text',
  'v-card-title', 'v-chip', 'v-col', 'v-container', 'v-divider', 'v-icon', 'v-list', 'v-list-item',
  'v-progress-circular', 'v-progress-linear', 'v-row',
].map(name => [name, slot]))
stubs.GaugeDistribution = true

const forecast = (data) => ({
  data: {
    data: {
      cave_name: 'Swildon\'s Hole',
      latitude: 51.25,
      longitude: -2.66,
      currently: null,
      hourly: { data: [] },
      river_levels: [],
      rain_gauges: [],
      pending_gauges: [],
      ...data,
    },
  },
})

const riverGauge = {
  name: 'Wookey',
  rloi_id: '3059',
  latest_value: 0.62,
  latest_time: '2026-12-03T08:00:00Z',
  reading: [{ dateTime: '2026-12-03T08:00:00Z', value: 0.62 }],
  trend: 'Steady',
  state: 'Normal',
  statistics: null,
}

const mountWeather = () => mount(CaveWeather, { props: { caveId: 7 }, global: { stubs } })

describe('CaveWeather pending gauges', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    apiMock.get.mockReset()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  const routes = (forecasts) => {
    apiMock.get.mockImplementation((url) => {
      if (url.endsWith('/weather/historic')) return Promise.resolve({ data: { data: null } })
      return Promise.resolve(forecasts.length > 1 ? forecasts.shift() : forecasts[0])
    })
  }

  const forecastCalls = () => apiMock.get.mock.calls.filter(([url]) => url.endsWith('/weather/forecast')).length

  it('shows a placeholder for a pending gauge, then its readings once the EA has them', async () => {
    routes([
      forecast({ pending_gauges: [{ type: 'river', name: 'Wookey', ref: '3059' }] }),
      forecast({ river_levels: [riverGauge] }),
    ])

    const wrapper = mountWeather()
    await flushPromises()

    expect(wrapper.find('[data-testid="pending-gauge-3059"]').text()).toContain('still preparing')
    expect(wrapper.find('[data-testid="river-gauge-3059"]').exists()).toBe(false)

    await vi.advanceTimersByTimeAsync(15000)
    await flushPromises()

    expect(forecastCalls()).toBe(2)
    expect(wrapper.find('[data-testid="pending-gauge-3059"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="river-gauge-3059"]').exists()).toBe(true)

    // Nothing pending, so no more requests.
    await vi.advanceTimersByTimeAsync(60000)
    expect(forecastCalls()).toBe(2)
  })

  it('stops asking after a few tries and says the readings are unavailable', async () => {
    routes([forecast({ pending_gauges: [{ type: 'rain', name: 'Priddy', ref: '52201' }] })])

    const wrapper = mountWeather()
    await flushPromises()

    await vi.advanceTimersByTimeAsync(15000 * 5)
    await flushPromises()

    expect(forecastCalls()).toBe(4)
    expect(wrapper.find('[data-testid="pending-gauge-52201"]').text()).toContain("hasn't sent this gauge's readings yet")
  })

  it('does not ask again when no gauge is pending', async () => {
    routes([forecast({ river_levels: [riverGauge] })])

    mountWeather()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60000)

    expect(forecastCalls()).toBe(1)
  })

  it('claims a typical range only for a gauge that has one', async () => {
    const sensor = { ...riverGauge, name: 'OFD1 Streamway', ref: 'thingspeak:2574933:1', source: 'thingspeak', source_url: 'https://thingspeak.com/channels/2574933', metadata: [] }
    const ranged = { ...riverGauge, metadata: { typicalRangeLow: 0.1, typicalRangeHigh: 0.9 } }
    routes([forecast({ river_levels: [sensor, ranged] })])

    const wrapper = mountWeather()
    await flushPromises()

    expect(wrapper.find('[data-testid="river-gauge-thingspeak:2574933:1"]').text()).not.toContain('typical range')
    expect(wrapper.find('[data-testid="river-gauge-3059"]').text()).toContain('Within typical range')
  })
})
