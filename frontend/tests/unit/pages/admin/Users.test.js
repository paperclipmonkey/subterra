import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'

// Mock vue-router. The query is mutable so a test can open the page the way
// the clubs page links to it (?club=<slug>).
const routeQuery = {}
vi.mock('vue-router', () => ({
    useRouter: () => ({
        push: vi.fn()
    }),
    useRoute: () => ({
        query: routeQuery
    })
}))

import Users from '@/pages/admin/users.vue'

// Mock api plugin
const mockGet = vi.fn()
const mockPut = vi.fn()
const mockDelete = vi.fn()

vi.mock('@/plugins/api', () => ({
    api: {
        get: (...args) => mockGet(...args),
        put: (...args) => mockPut(...args),
        delete: (...args) => mockDelete(...args),
    }
}))

// Mock app store
vi.mock('@/stores/app', () => ({
    useAppStore: vi.fn(() => ({
        user: { id: 1, name: 'Test Admin', is_admin: true }
    }))
}))

// Mock notification store
vi.mock('@/stores/notifications', () => ({
    useNotificationStore: vi.fn(() => ({
        showError: vi.fn(),
        showSuccess: vi.fn()
    }))
}))

const mockUsers = [
    { id: 1, name: 'User One', email: 'one@example.com', is_admin: false, clubs: [], created_at: '2024-01-01T12:00:00Z' },
    { id: 2, name: 'User Two', email: 'two@example.com', is_admin: false, clubs: [], created_at: '2024-01-02T12:00:00Z' }
]

describe('Admin Users Page', () => {
    beforeEach(() => {
        vi.clearAllMocks()
        for (const key of Object.keys(routeQuery)) delete routeQuery[key]
        mockGet.mockResolvedValue({ data: { data: mockUsers } })
    })

    it('renders user list and handles deletion', async () => {
        const wrapper = mount(Users, {
            global: {
                stubs: {
                    'v-container': { template: '<div class="v-container"><slot /></div>' },
                    'v-row': { template: '<div class="v-row"><slot /></div>' },
                    'v-col': { template: '<div class="v-col"><slot /></div>' },
                    'v-data-table': {
                        props: ['items', 'headers'],
                        template: `
              <div class="v-data-table">
                <div v-for="item in items" :key="item.id" class="user-row">
                  <span class="user-name">{{ item.name }}</span>
                  <slot name="item.actions" :item="item" />
                </div>
              </div>
            `
                    },
                    'v-btn': {
                        template: '<button class="v-btn" @click="$emit(\'click\', $event)"><slot /></button>'
                    },
                    'v-icon': true,
                    'v-tooltip': { template: '<div><slot /></div>' },
                    'v-dialog': {
                        props: ['modelValue'],
                        template: '<div v-if="modelValue" class="v-dialog"><slot /></div>'
                    },
                    'v-card': { template: '<div class="v-card"><slot /></div>' },
                    'v-card-title': { template: '<div class="v-card-title"><slot /></div>' },
                    'v-card-text': { template: '<div class="v-card-text"><slot /></div>' },
                    'v-card-actions': { template: '<div class="v-card-actions"><slot /></div>' },
                    'v-spacer': true,
                    'v-chip': true,
                    'v-text-field': true
                }
            }
        })

        // Wait for initial fetch
        await new Promise(resolve => setTimeout(resolve, 0))
        await wrapper.vm.$nextTick()

        expect(wrapper.text()).toContain('User One')
        expect(wrapper.text()).toContain('User Two')

        // Find delete button for User One (id: 1)
        const userRows = wrapper.findAll('.user-row')
        const firstUserRow = userRows.find(row => row.text().includes('User One'))
        // The actions slot now also renders a "Merge" button before the delete
        // button, so pick the delete button by its tooltip text rather than
        // assuming it's the first '.v-btn'.
        const deleteBtn = firstUserRow.findAll('.v-btn').find(btn => btn.text().includes('Delete User'))

        // Check if dialog is hidden
        expect(wrapper.find('.v-dialog').exists()).toBe(false)

        // Click delete
        await deleteBtn.trigger('click')

        // Dialog should be visible
        expect(wrapper.find('.v-dialog').exists()).toBe(true)
        expect(wrapper.find('.v-dialog').text()).toContain('Are you sure you want to delete User One?')

        // Mock successful deletion
        mockDelete.mockResolvedValue({})

        // Click confirm in dialog
        const confirmBtn = wrapper.find('.v-dialog').findAll('.v-btn').find(btn => btn.text().includes('Delete Permanently'))
        await confirmBtn.trigger('click')

        // Verify API call
        expect(mockDelete).toHaveBeenCalled()

        // Wait for state update
        await wrapper.vm.$nextTick()

        // User One should be removed from the list
        expect(wrapper.text()).not.toContain('User One')
        expect(wrapper.text()).toContain('User Two')
    })

    describe('club-wide feature access', () => {
        const caving = { id: 10, name: 'Caving Club', slug: 'caving-club', status: 'approved' }
        const potholers = { id: 11, name: 'Potholers', slug: 'potholers', status: 'approved' }
        const role = (slug) => ({ id: slug, name: slug, slug })

        const clubUsers = [
            // The acting admin (id 1) is a member, but must never be sent.
            { id: 1, name: 'Me Admin', email: 'me@example.com', clubs: [caving], roles: [role('platform_admin')], created_at: '2024-01-01T12:00:00Z' },
            { id: 2, name: 'Has Access', email: 'a@example.com', clubs: [caving], roles: [role('callout_access')], created_at: '2024-01-02T12:00:00Z' },
            { id: 3, name: 'No Access', email: 'b@example.com', clubs: [caving], roles: [], created_at: '2024-01-03T12:00:00Z' },
            { id: 4, name: 'Pending Member', email: 'c@example.com', clubs: [{ ...caving, status: 'pending' }], roles: [], created_at: '2024-01-04T12:00:00Z' },
            { id: 5, name: 'Other Club', email: 'd@example.com', clubs: [potholers], roles: [], created_at: '2024-01-05T12:00:00Z' },
        ]

        const stubs = {
            'v-container': { template: '<div><slot /></div>' },
            'v-row': { template: '<div><slot /></div>' },
            'v-col': { template: '<div><slot /></div>' },
            'v-data-table': {
                props: ['items'],
                template: '<div><div v-for="item in items" :key="item.id" class="user-row">{{ item.name }}</div></div>',
            },
            'v-alert': { template: '<div class="v-alert" v-bind="$attrs"><slot /></div>' },
            'v-btn': {
                inheritAttrs: false,
                props: ['disabled'],
                template: '<button class="v-btn" :data-test="$attrs[\'data-test\']" :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
            },
            'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" class="v-dialog"><slot /></div>' },
            'v-card': { template: '<div v-bind="$attrs"><slot /></div>' },
            'v-card-title': { template: '<div><slot /></div>' },
            'v-card-text': { template: '<div><slot /></div>' },
            'v-card-actions': { template: '<div><slot /></div>' },
            'v-autocomplete': true,
            'v-select': true,
            'v-text-field': true,
            'v-tooltip': true,
            'v-icon': true,
            'v-spacer': true,
            'v-chip': true,
        }

        const flush = () => new Promise(resolve => setTimeout(resolve, 0))

        it('narrows to a club\'s approved members and grants callout access to them', async () => {
            routeQuery.club = 'caving-club'
            mockGet.mockResolvedValue({ data: { data: clubUsers } })
            mockPut.mockResolvedValue({
                data: {
                    changed: 1,
                    skipped: 0,
                    data: [
                        { ...clubUsers[1] },
                        { ...clubUsers[2], roles: [role('callout_access')] },
                    ],
                },
            })

            const wrapper = mount(Users, { global: { stubs } })
            await flush()
            await wrapper.vm.$nextTick()

            const names = wrapper.findAll('.user-row').map(r => r.text())
            expect(names).toEqual(['Me Admin', 'Has Access', 'No Access'])
            expect(wrapper.find('[data-test="bulk-bar"]').text()).toContain('3')

            await wrapper.find('[data-test="bulk-grant-callout"]').trigger('click')
            const dialog = wrapper.find('[data-test="bulk-dialog"]')
            expect(dialog.text()).toContain('Caving Club')
            // Only "No Access" lacks the role; the admin is never changed.
            expect(dialog.text()).toContain('1 will change')

            await wrapper.find('[data-test="bulk-confirm"]').trigger('click')
            await flush()

            expect(mockPut).toHaveBeenCalledWith('/api/admin/users/bulk-role/callout_access', {
                user_ids: [2, 3],
                grant: true,
            })
            expect(wrapper.find('.v-dialog').exists()).toBe(false)
        })

        it('shows no bulk actions until the list is filtered', async () => {
            mockGet.mockResolvedValue({ data: { data: clubUsers } })

            const wrapper = mount(Users, { global: { stubs } })
            await flush()
            await wrapper.vm.$nextTick()

            expect(wrapper.findAll('.user-row')).toHaveLength(5)
            expect(wrapper.find('[data-test="bulk-bar"]').exists()).toBe(false)
        })
    })
})
