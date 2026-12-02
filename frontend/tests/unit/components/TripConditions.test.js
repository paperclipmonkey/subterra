import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import TripConditions from '@/components/TripConditions.vue'
import { api } from '@/plugins/api'

vi.mock('@/plugins/api', () => ({ api: { get: vi.fn() } }))

vi.mock('chart.js', () => ({
  Chart: { register: vi.fn() },
  BarElement: {},
  CategoryScale: {},
  Filler: {},
  LinearScale: {},
  LineElement: {},
  PointElement: {},
  Tooltip: {},
}))

vi.mock('vue-chartjs', () => ({
  Bar: { template: '<div />', props: ['data', 'options', 'plugins'] },
  Line: { template: '<div />', props: ['data', 'options', 'plugins'] },
}))

const stubs = {
  'v-card': { template: '<div><slot /></div>' },
  'v-card-title': { template: '<div class="title" @click="$emit(\'click\')"><slot /></div>', emits: ['click'] },
  'v-card-text': { template: '<div><slot /></div>' },
  'v-chip': { template: '<span class="v-chip"><slot /></span>' },
  'v-icon': true,
  'v-spacer': true,
  'v-divider': true,
  GaugeDistribution: true,
}

const trip = { id: 'abc12345', start_time: '2026-03-14T11:00:00Z', end_time: '2026-03-14T15:00:00Z' }

const river = {
  type: 'river',
  ref: '3059',
  name: 'Wookey',
  readings: {
    entry: { time: '2026-03-14T11:00:00Z', value: 0.69 },
    exit: { time: '2026-03-14T15:00:00Z', value: 0.71 },
    peak: { time: '2026-03-14T14:30:00Z', value: 0.74 },
    low: { time: '2026-03-14T11:00:00Z', value: 0.69 },
    series: [['2026-03-14T08:00:00Z', 0.68], ['2026-03-14T18:00:00Z', 0.7]],
  },
  statistics: { period_start: '2021-03-16', period_end: '2026-03-15', level: { percentile: 70, month_percentile: 58 } },
  now: { value: 1.16, time: '2026-12-02T18:00:00Z', trend: 'Rising' },
}

const mountIt = async gauges => {
  api.get.mockResolvedValueOnce({ data: { data: { gauges } } })
  const wrapper = mount(TripConditions, { props: { trip }, global: { stubs } })
  await flushPromises()
  return wrapper
}

describe('TripConditions', () => {
  beforeEach(() => api.get.mockReset())

  it('renders nothing when the trip has no gauge readings', async () => {
    const wrapper = await mountIt([])
    expect(api.get).toHaveBeenCalledWith('/api/trips/abc12345/conditions')
    expect(wrapper.find('[data-testid="trip-conditions"]').exists()).toBe(false)
  })

  it('describes the river during the trip and how it compares with now', async () => {
    const wrapper = await mountIt([river])
    expect(wrapper.text()).toContain('Wookey 0.69 m · Typical for March')

    await wrapper.find('.title').trigger('click')

    expect(wrapper.text()).toContain('58th percentile for March')
    expect(wrapper.text()).toContain('Rose 2 cm while you were underground, peaking at 0.74 m')
    expect(wrapper.find('[data-testid="trip-conditions-difference"]').text()).toBe('47 cm higher now')
  })
})
