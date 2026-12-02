import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import Dashboard from '@/pages/admin/dashboard.vue'

const mockGet = vi.fn()
vi.mock('@/plugins/api', () => ({
  api: { get: (...args) => mockGet(...args) },
}))

vi.mock('chart.js', () => ({
  Chart: { register: vi.fn() },
  CategoryScale: {}, LinearScale: {}, PointElement: {}, LineElement: {}, BarElement: {}, Filler: {}, Tooltip: {}, Legend: {},
}))

vi.mock('vue-chartjs', () => ({
  Line: { name: 'Line', template: '<div class="mock-line-chart"></div>', props: ['data', 'options'] },
  Bar: { name: 'Bar', template: '<div class="mock-bar-chart"></div>', props: ['data', 'options'] },
}))

const usage = {
  tracking_since: '2026-11-20',
  active_users: {
    day: { current: 4, previous: 6 },
    week: { current: 17, previous: 15 },
    month: { current: 42, previous: 0 },
  },
  labels: ['2026-12-01', '2026-12-02'],
  series: { active_users: [6, 4], signups: [1, 0], trips: [2, 3] },
  monthly_active_users: [{ month: '2026-12', total: 42 }],
  activity: [
    { key: 'trips', label: 'Trips logged', current: 9, previous: 5 },
    { key: 'signups', label: 'New sign-ups', current: 2, previous: 2 },
  ],
  totals: { users: 120, trips: 900, caves: 300, cave_systems: 250, clubs: 8 },
}

const popular = {
  labels: [],
  data: [{ type: 'Cave', id: 1, identifier: 'swildons', name: "Swildon's Hole", total_interactions: 12, sparkline: [0, 1, 2] }],
}

const clubs = {
  data: [
    { id: 1, name: 'Red Rose CPC', slug: 'rrcpc', members: 40, new_members: 3, trips_logged: 12, views: 30, active_members: 18, active_members_last_month: 15 },
    { id: 2, name: 'Tiny Club', slug: 'tiny', members: 2, new_members: 0, trips_logged: 0, views: 1, active_members: null, active_members_last_month: 0 },
  ],
}

const dataTableStub = {
  props: ['items'],
  template: `<table><tr v-for="item in items" :key="item.id">
    <td><slot name="item.name" :item="item" /></td>
    <td class="active"><slot name="item.active_members" :item="item" /></td>
  </tr></table>`,
}

const passthrough = { template: '<div><slot name="prepend" /><slot /><slot name="append" /></div>' }
const mountDashboard = () => mount(Dashboard, {
  global: {
    stubs: Object.fromEntries([
      'v-container', 'v-row', 'v-col', 'v-card', 'v-card-title', 'v-card-text', 'v-alert', 'v-chip',
      'v-btn-toggle', 'v-btn', 'v-list', 'v-list-item', 'v-list-item-title', 'v-list-item-subtitle',
    ].map((tag) => [tag, passthrough]).concat([['v-icon', true], ['v-data-table', dataTableStub], ['router-link', passthrough]])),
  },
})

describe('admin/dashboard.vue', () => {
  beforeEach(() => {
    mockGet.mockReset()
    mockGet.mockImplementation((url) =>
      Promise.resolve({ data: url.endsWith('/usage') ? usage : url.endsWith('/clubs') ? clubs : popular })
    )
  })

  it('shows active users, activity and most viewed records', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    expect(mockGet).toHaveBeenCalledWith('/api/admin/dashboard/usage', { params: { days: 30 } })
    expect(wrapper.findAll('[data-test="active-users"]').map((n) => n.text())).toEqual(['4', '17', '42'])
    expect(wrapper.find('[data-test="activity-trips"]').text()).toContain('+4 vs 5')
    expect(wrapper.find('[data-test="activity-signups"]').text()).toContain('Same as before')
    expect(wrapper.text()).toContain("Swildon's Hole")

    const daily = wrapper.findAllComponents({ name: 'Line' })[0]
    expect(daily.props('data').datasets[0].data).toEqual([6, 4])
  })

  it('lists clubs and shows withheld active-member counts as <3', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    expect(mockGet).toHaveBeenCalledWith('/api/admin/dashboard/clubs', { params: { days: 30 } })
    expect(wrapper.findAll('[data-test="clubs-table"] .active').map((n) => n.text())).toEqual(['18', '<3'])
  })

  it('refetches usage and clubs when the range changes', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    wrapper.vm.days = 90
    await flushPromises()

    expect(mockGet).toHaveBeenCalledWith('/api/admin/dashboard/usage', { params: { days: 90 } })
    expect(mockGet).toHaveBeenCalledWith('/api/admin/dashboard/clubs', { params: { days: 90 } })
  })
})
