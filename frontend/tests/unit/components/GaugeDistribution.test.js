import { describe, it, expect, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import GaugeDistribution from '@/components/GaugeDistribution.vue'

vi.mock('chart.js', () => ({
  Chart: { register: vi.fn() },
  BarElement: {},
  CategoryScale: {},
  LinearScale: {},
  Tooltip: {},
}))

vi.mock('vue-chartjs', () => ({
  Bar: {
    name: 'Bar',
    template: '<div class="mock-bar-chart"></div>',
    props: ['data', 'options', 'plugins'],
  },
}))

const stubs = {
  'v-chip': { template: '<span class="v-chip"><slot /></span>' },
  'v-btn-toggle': {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: '<div class="v-btn-toggle"><slot /></div>',
  },
  'v-btn': {
    props: ['value', 'disabled'],
    template: '<button class="v-btn" :data-value="value" :disabled="disabled" @click="$parent.$emit(\'update:modelValue\', value)"><slot /></button>',
  },
  'v-spacer': true,
}

const context = {
  value: 0.62,
  percentile: 81.4,
  median: 0.5,
  samples: 175000,
  month: 12,
  month_percentile: 34.0,
  month_median: 0.66,
  month_samples: 14800,
  histogram: {
    edges: [0.4, 0.5, 0.6, 0.7, 0.8],
    counts: [10, 40, 30, 20],
    month_counts: [1, 4, 10, 5],
  },
}

const mountIt = (props = {}) => mount(GaugeDistribution, {
  props: {
    context,
    periodStart: '2021-12-01',
    periodEnd: '2026-11-30',
    unit: 'm',
    kind: 'level',
    trend: 'Rising',
    typicalRange: [0.42, 0.77],
    ...props,
  },
  global: { stubs },
})

describe('GaugeDistribution.vue', () => {
  it('says where the value sits over the whole year', () => {
    const wrapper = mountIt()
    expect(wrapper.find('[data-testid="distribution-sentence"]').text()).toBe('Higher than 81% of readings since Dec 2021.')
    expect(wrapper.find('[data-testid="distribution-band"]').text()).toBe('Higher than usual')
    expect(wrapper.find('[data-testid="distribution-caption"]').text()).toContain('1 Dec 2021 – 30 Nov 2026')
    expect(wrapper.find('[data-testid="distribution-caption"]').text()).toContain('Shaded: EA typical range.')
  })

  it('switches to the current month', async () => {
    const wrapper = mountIt()
    await wrapper.find('button[data-value="month"]').trigger('click')

    expect(wrapper.find('[data-testid="distribution-sentence"]').text()).toBe('Lower than 66% of December readings (2021–2026).')
    expect(wrapper.find('[data-testid="distribution-band"]').text()).toBe('Typical for December')
    // The month's own counts, as shares of the month.
    const data = wrapper.findComponent({ name: 'Bar' }).props('data')
    expect(data.datasets[0].data).toEqual([5, 20, 50, 25])
    expect(wrapper.find('[data-testid="distribution-caption"]').text()).toContain('Median 0.66 m.')
  })

  it('highlights the bar holding the current value and marks it', () => {
    const wrapper = mountIt()
    const bar = wrapper.findComponent({ name: 'Bar' })
    const colors = bar.props('data').datasets[0].backgroundColor
    expect(colors[2]).toBe('#1E88E5')
    expect(colors[0]).not.toBe('#1E88E5')
    expect(bar.props('data').labels).toEqual(['≤ 0.50 m', '0.50–0.60 m', '0.60–0.70 m', '≥ 0.70 m'])

    const marker = bar.props('options').plugins.gaugeMarker
    expect(marker.value).toBe(0.62)
    expect(marker.label).toBe('Now 0.62 m ↑')
    expect(marker.typicalRange).toEqual([0.42, 0.77])
  })

  it('labels a value beyond the histogram as off the scale', () => {
    const wrapper = mountIt({ trend: 'Steady', context: { ...context, value: 1.16, percentile: 100 } })
    const marker = wrapper.findComponent({ name: 'Bar' }).props('options').plugins.gaugeMarker
    expect(marker.label).toBe('Now 1.16 m — off the scale ▸')
    expect(wrapper.find('[data-testid="distribution-sentence"]').text()).toBe('Higher than all readings since Dec 2021.')
  })

  it('describes a dry spell rather than a percentile', () => {
    const wrapper = mountIt({
      kind: 'rain',
      unit: 'mm',
      noun: 'days',
      typicalRange: null,
      context: { ...context, value: 0, percentile: 25, dry_fraction: 0.48 },
    })
    expect(wrapper.find('[data-testid="distribution-sentence"]').text()).toBe('No rain — 48% of days are dry here.')
  })

  it('uses rain words for rain', () => {
    const wrapper = mountIt({ kind: 'rain', unit: 'mm', noun: 'days', typicalRange: null, context: { ...context, value: 12, percentile: 93 } })
    expect(wrapper.find('[data-testid="distribution-sentence"]').text()).toBe('Wetter than 93% of days since Dec 2021.')
    expect(wrapper.find('[data-testid="distribution-band"]').text()).toBe('Unusually wet')
  })
})
