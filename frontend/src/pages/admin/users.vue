<template>
  <v-container>
    <v-row>
      <v-col>
        <h1>User Administration</h1>
        <v-text-field
          v-model="search"
          :append-inner-icon="mdiMagnify"
          label="Search Users (Name, Email)"
          single-line
          hide-details
          class="mb-4"
        />
        <v-row dense class="mb-2">
          <v-col cols="12" md="6">
            <v-autocomplete
              v-model="clubFilter"
              :items="clubOptions"
              item-title="name"
              item-value="slug"
              label="Club (approved members)"
              :prepend-inner-icon="mdiAccountGroup"
              density="comfortable"
              hide-details
              clearable
              data-test="club-filter"
            />
          </v-col>
          <v-col cols="12" md="6">
            <v-select
              v-model="accessFilter"
              :items="accessFilterOptions"
              label="Feature access"
              :prepend-inner-icon="mdiFilterVariant"
              density="comfortable"
              hide-details
              clearable
              data-test="access-filter"
            />
          </v-col>
        </v-row>

        <v-alert
          v-if="isFiltered"
          variant="tonal"
          color="primary"
          density="compact"
          class="mb-4"
          data-test="bulk-bar"
        >
          <div class="d-flex flex-wrap align-center ga-2">
            <span class="mr-auto">
              <strong>{{ bulkTargets.length }}</strong>
              {{ bulkTargets.length === 1 ? 'user matches' : 'users match' }} these filters.
            </span>
            <v-btn
              v-for="action in bulkActions"
              :key="action.key"
              size="small"
              :variant="action.grant ? 'flat' : 'outlined'"
              :color="action.color"
              :prepend-icon="action.icon"
              :disabled="!bulkTargets.length"
              :data-test="`bulk-${action.key}`"
              @click="openBulkDialog(action)"
            >
              {{ action.label }}
            </v-btn>
          </div>
        </v-alert>

        <v-data-table
          :headers="headers"
          :items="visibleUsers"
          :loading="loading"
          :items-per-page="50"
          :items-per-page-options="[25, 50, 100, { value: -1, title: 'All' }]"
          :sort-by="[{ key: 'created_at', order: 'desc' }]"
          class="elevation-1"
          item-value="id"
          @click:row="handleRowClick"
        >
          <template #item.clubs="{ item }">
            <div class="d-flex ga-2 mt-2">
              <v-chip
                v-for="club in item.clubs"
                :key="club.id"
                :color="club.status === 'approved' ? 'green' : 'orange'"
                size="small"
                :style="club.status === 'pending' ? 'cursor: pointer' : ''"
                @click.stop="club.status === 'pending' ? approveMembership(item, club) : null"
              >
                {{ club.name }}
                <v-tooltip v-if="club.status === 'pending'" activator="parent" location="top">
                  Click to approve membership
                </v-tooltip>
              </v-chip>
            </div>
          </template>
          <template #item.roles="{ item }">
            <div class="d-flex ga-1 flex-wrap py-1" @click.stop>
              <v-chip
                v-for="role in allRoles"
                :key="role.slug"
                :color="hasRole(item, role.slug) ? role.color : 'grey-lighten-2'"
                :variant="hasRole(item, role.slug) ? 'flat' : 'outlined'"
                size="small"
                :loading="item.loadingRole === role.slug"
                :style="isSelf(item) ? 'opacity: 0.5; cursor: not-allowed' : 'cursor: pointer'"
                :disabled="isSelf(item)"
                @click.stop="isSelf(item) ? null : toggleRole(item, role.slug)"
              >
                <v-icon start size="x-small">{{ role.icon }}</v-icon>
                {{ role.label }}
                <v-tooltip activator="parent" location="top">
                  {{ isSelf(item) ? 'Cannot modify your own roles' : (hasRole(item, role.slug) ? `Remove ${role.label}` : `Assign ${role.label}`) }}
                </v-tooltip>
              </v-chip>
            </div>
          </template>
          <template #item.pip="{ item }">
            <div @click.stop>
              <v-tooltip location="top">
                <template #activator="{ props }">
                  <div v-bind="props" style="display:inline-flex">
                    <v-checkbox
                      :model-value="hasRole(item, 'platform_admin') || hasRole(item, 'pip_access')"
                      :disabled="isSelf(item) || hasRole(item, 'platform_admin') || item.loadingRole === 'pip_access'"
                      :loading="item.loadingRole === 'pip_access'"
                      density="compact"
                      hide-details
                      color="deep-purple"
                      :prepend-icon="mdiRobotOutline"
                      @update:model-value="toggleRole(item, 'pip_access')"
                    />
                  </div>
                </template>
                <span v-if="hasRole(item, 'platform_admin')">Platform admins always have Pip access.</span>
                <span v-else-if="isSelf(item)">Cannot modify your own roles.</span>
                <span v-else-if="hasRole(item, 'pip_access')">Revoke Pip access</span>
                <span v-else>Grant Pip access (opt-in beta)</span>
              </v-tooltip>
            </div>
          </template>
          <template #item.callout="{ item }">
            <div @click.stop>
              <v-tooltip location="top">
                <template #activator="{ props }">
                  <div v-bind="props" style="display:inline-flex">
                    <v-checkbox
                      :model-value="hasRole(item, 'platform_admin') || hasRole(item, 'duty_officer') || hasRole(item, 'callout_access')"
                      :disabled="isSelf(item) || hasRole(item, 'platform_admin') || hasRole(item, 'duty_officer') || item.loadingRole === 'callout_access'"
                      :loading="item.loadingRole === 'callout_access'"
                      density="compact"
                      hide-details
                      color="warning"
                      :prepend-icon="mdiAlertOctagram"
                      @update:model-value="toggleRole(item, 'callout_access')"
                    />
                  </div>
                </template>
                <span v-if="hasRole(item, 'platform_admin') || hasRole(item, 'duty_officer')">Admins and duty officers always have callout access.</span>
                <span v-else-if="isSelf(item)">Cannot modify your own roles.</span>
                <span v-else-if="hasRole(item, 'callout_access')">Revoke callout access</span>
                <span v-else>Grant callout access</span>
              </v-tooltip>
            </div>
          </template>
          <template #item.created_at="{ item }">
            {{ moment(item.created_at).format('DD/MM/YYYY') }}
          </template>
          <template #item.actions="{ item }">
            <v-btn
              icon
              variant="text"
              size="small"
              color="primary"
              @click.stop="openMergeDialog(item)"
            >
              <v-icon :icon="mdiCallMerge" />
              <v-tooltip activator="parent" location="top">Merge Duplicate Account</v-tooltip>
            </v-btn>
            <v-btn
              icon
              variant="text"
              size="small"
              color="error"
              :loading="item.loadingDelete"
              @click.stop="confirmDelete(item)"
            >
              <v-icon :icon="mdiDelete" />
              <v-tooltip activator="parent" location="top">Delete User</v-tooltip>
            </v-btn>
          </template>
        </v-data-table>
      </v-col>
    </v-row>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="400">
      <v-card>
        <v-card-title class="text-headline-small bg-error text-white">
          Delete User?
        </v-card-title>
        <v-card-text class="pt-4">
          Are you sure you want to delete <strong>{{ userToDelete?.name || userToDelete?.email }}</strong>?
          <br><br>
          This will permanently remove their profile, trips, and sensitive safety data. This action cannot be undone.
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="cancelDelete">Cancel</v-btn>
          <v-btn color="error" variant="flat" @click="executeDelete">Delete Permanently</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Bulk feature-access confirmation -->
    <v-dialog v-model="bulkDialog" max-width="480">
      <v-card v-if="bulkAction" data-test="bulk-dialog">
        <v-card-title class="text-headline-small">
          {{ bulkAction.label }}?
        </v-card-title>
        <v-card-text>
          <p class="mb-2">
            {{ bulkAction.grant ? 'Grant' : 'Revoke' }} {{ bulkAction.feature }} for the
            <strong>{{ bulkTargets.length }}</strong>
            {{ bulkTargets.length === 1 ? 'user' : 'users' }} matching your filters<span v-if="clubFilterName">
              (members of <strong>{{ clubFilterName }}</strong>)</span>.
          </p>
          <p class="text-body-small text-medium-emphasis mb-0">
            {{ bulkChangeCount }} will change; the rest already
            {{ bulkAction.grant ? 'have' : 'lack' }} it.
            <span v-if="bulkTargetsIncludeSelf">Your own account is left unchanged.</span>
            <span v-if="bulkAction.role === 'callout_access'">
              Admins and duty officers keep callout access regardless.
            </span>
          </p>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="bulkDialog = false">Cancel</v-btn>
          <v-btn
            :color="bulkAction.color"
            variant="flat"
            :loading="bulkSubmitting"
            data-test="bulk-confirm"
            @click="executeBulk"
          >
            {{ bulkAction.grant ? 'Grant' : 'Revoke' }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Merge Duplicate Account Dialog -->
    <v-dialog v-model="mergeDialog" max-width="640" @update:model-value="onMergeDialogToggle">
      <v-card>
        <v-card-title class="text-headline-small">
          Merge Duplicate Account
        </v-card-title>
        <v-card-text>
          <p class="text-body-medium mb-4">
            Use this when the same person has two profiles — for example, they lost access to
            their old account and signed up again. All trips, club/medal/role memberships,
            bookings, callouts and other data will be moved onto the account you keep, and the
            other account will be permanently deleted.
          </p>

          <div class="d-flex align-center ga-2 mb-2">
            <v-autocomplete
              v-model="mergeSourceId"
              :items="mergeableUsers(mergeTargetId)"
              item-title="name"
              item-value="id"
              label="Duplicate account (will be deleted)"
              :prepend-inner-icon="mdiAccountRemove"
              density="comfortable"
              clearable
              @update:model-value="fetchMergePreview"
            >
              <template #item="{ props, item }">
                <v-list-item v-bind="props" :subtitle="item.email" />
              </template>
            </v-autocomplete>
            <v-btn
              icon
              variant="text"
              :disabled="!mergeSourceId || !mergeTargetId"
              @click="swapMergeSides"
            >
              <v-icon :icon="mdiSwapHorizontal" />
              <v-tooltip activator="parent" location="top">Swap</v-tooltip>
            </v-btn>
          </div>

          <v-autocomplete
            v-model="mergeTargetId"
            :items="mergeableUsers(mergeSourceId)"
            item-title="name"
            item-value="id"
            label="Account to keep (merge target)"
            :prepend-inner-icon="mdiAccountCheck"
            density="comfortable"
            clearable
            class="mb-2"
            @update:model-value="fetchMergePreview"
          >
            <template #item="{ props, item }">
              <v-list-item v-bind="props" :subtitle="item.email" />
            </template>
          </v-autocomplete>

          <v-alert v-if="mergeError" type="error" variant="tonal" class="mb-4">
            {{ mergeError }}
          </v-alert>

          <v-skeleton-loader v-if="mergePreviewLoading" type="article" />

          <template v-else-if="mergePreview">
            <v-alert type="warning" variant="tonal" class="mb-4">
              <strong>{{ mergePreview.source.name }}</strong> ({{ mergePreview.source.email }})
              will be permanently deleted. This cannot be undone.
            </v-alert>

            <v-table density="compact" class="mb-2">
              <thead>
                <tr>
                  <th>Data</th>
                  <th class="text-right">Keep ({{ mergePreview.target.name }})</th>
                  <th class="text-right">Duplicate ({{ mergePreview.source.name }})</th>
                  <th class="text-right">After merge</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in mergePreviewRows" :key="row.key">
                  <td>{{ row.label }}</td>
                  <td class="text-right">{{ mergePreview.target[row.key] }}</td>
                  <td class="text-right">{{ mergePreview.source[row.key] }}</td>
                  <td class="text-right">{{ mergePreview.result[row.key] }}</td>
                </tr>
              </tbody>
            </v-table>

            <p v-if="mergePreview.result.shared_trips_count || mergePreview.result.shared_clubs_count" class="text-body-small text-medium-emphasis">
              Shared memberships (same trip or club on both accounts) are combined rather than duplicated.
            </p>
          </template>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="mergeDialog = false">Cancel</v-btn>
          <v-btn
            color="primary"
            variant="flat"
            :disabled="!mergePreview"
            :loading="mergeSubmitting"
            @click="executeMerge"
          >
            Merge Accounts
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-container>

</template>

<script setup>
import {
  mdiAccountCheck,
  mdiAccountGroup,
  mdiAccountRemove,
  mdiAlertOctagram,
  mdiCallMerge,
  mdiDatabaseEdit,
  mdiDelete,
  mdiFilterVariant,
  mdiKey,
  mdiMagnify,
  mdiPhoneInTalk,
  mdiRobotOutline,
  mdiShieldCrown,
  mdiSwapHorizontal,
} from '@mdi/js'

import moment from 'moment'
import { computed, ref, watch, onBeforeUnmount, onMounted } from 'vue'
import { api } from '@/plugins/api'
import { useRouter } from 'vue-router'
import { useAppStore } from '@/stores/app'
import { useNotificationStore } from '@/stores/notifications'

const users = ref([])
const loading = ref(false)
const search = ref('')
// The table filters on this, not `search`, so typing doesn't re-filter and
// re-render the table on every keystroke.
const appliedSearch = ref('')
const router = useRouter()
const currentRoute = useRoute()
const appStore = useAppStore()
const notificationStore = useNotificationStore()

const allRoles = [
  { slug: 'platform_admin', label: 'Platform Admin', color: 'purple', icon: mdiShieldCrown },
  { slug: 'duty_officer', label: 'Duty Officer', color: 'blue', icon: mdiPhoneInTalk },
  { slug: 'data_admin', label: 'Data Admin', color: 'teal', icon: mdiDatabaseEdit },
  { slug: 'access_officer', label: 'Access Officer', color: 'amber-darken-2', icon: mdiKey },
]

const headers = [
  { title: 'Name', key: 'name', sortable: true },
  { title: 'Email', key: 'email', sortable: true },
  { title: 'Roles', key: 'roles', sortable: false, align: 'start' },
  { title: 'Pip', key: 'pip', sortable: false, align: 'center' },
  { title: 'Callout', key: 'callout', sortable: false, align: 'center' },
  { title: 'Clubs', key: 'clubs', sortable: true },
  { title: 'Joined', key: 'created_at', sortable: true },
  { title: 'Actions', key: 'actions', sortable: false, align: 'center' },
]

// Only name and email are worth searching (not the roles/clubs objects).
const matchesSearch = (user, query) => {
  const q = String(query ?? '').trim().toLowerCase()
  if (!q) return true
  return (user.name ?? '').toLowerCase().includes(q) || (user.email ?? '').toLowerCase().includes(q)
}

// --- Club & feature-access filters ---
// Narrowing the table to a club (and/or who does or doesn't have a feature)
// is what lets an admin switch a feature on for a whole club in one go: the
// bulk actions apply to exactly the rows these filters leave.
const clubFilter = ref(null)
const accessFilter = ref(null)

// Effective access, not just the opt-in role: admins (and, for callouts, duty
// officers) always have the feature, so they never show as lacking it.
const hasCalloutAccess = (user) => ['platform_admin', 'duty_officer', 'callout_access'].some(r => hasRole(user, r))
const hasPipAccess = (user) => ['platform_admin', 'pip_access'].some(r => hasRole(user, r))

const accessFilterOptions = [
  { title: 'Has callout access', value: 'callout:yes' },
  { title: 'No callout access', value: 'callout:no' },
  { title: 'Has Pip access', value: 'pip:yes' },
  { title: 'No Pip access', value: 'pip:no' },
]

const matchesAccess = (user) => {
  if (!accessFilter.value) return true
  const [feature, want] = accessFilter.value.split(':')
  const has = feature === 'callout' ? hasCalloutAccess(user) : hasPipAccess(user)
  return want === 'yes' ? has : !has
}

const matchesClub = (user) => !clubFilter.value
  || (user.clubs ?? []).some(c => c.slug === clubFilter.value && c.status === 'approved')

// Every club any listed user belongs to, for the filter dropdown.
const clubOptions = computed(() => {
  const bySlug = new Map()
  for (const user of users.value) {
    for (const club of user.clubs ?? []) {
      if (!bySlug.has(club.slug)) bySlug.set(club.slug, { slug: club.slug, name: club.name })
    }
  }
  return [...bySlug.values()].sort((a, b) => a.name.localeCompare(b.name))
})

const clubFilterName = computed(() => clubOptions.value.find(c => c.slug === clubFilter.value)?.name ?? null)

const visibleUsers = computed(() => users.value.filter(user =>
  matchesClub(user) && matchesAccess(user) && matchesSearch(user, appliedSearch.value),
))

const isFiltered = computed(() => Boolean(clubFilter.value || accessFilter.value || appliedSearch.value.trim()))

// --- Bulk feature access ---
const bulkActions = [
  { key: 'grant-callout', role: 'callout_access', grant: true, feature: 'callout access', label: 'Grant callout access', color: 'warning', icon: mdiAlertOctagram },
  { key: 'revoke-callout', role: 'callout_access', grant: false, feature: 'callout access', label: 'Revoke callout access', color: 'warning', icon: mdiAlertOctagram },
  { key: 'grant-pip', role: 'pip_access', grant: true, feature: 'Pip access', label: 'Grant Pip access', color: 'deep-purple', icon: mdiRobotOutline },
  { key: 'revoke-pip', role: 'pip_access', grant: false, feature: 'Pip access', label: 'Revoke Pip access', color: 'deep-purple', icon: mdiRobotOutline },
]

const bulkTargets = visibleUsers
const bulkDialog = ref(false)
const bulkAction = ref(null)
const bulkSubmitting = ref(false)

const bulkTargetsIncludeSelf = computed(() => bulkTargets.value.some(isSelf))

// How many rows the action would actually change (the role itself, ignoring
// access that admins/duty officers get regardless). Self is never changed.
const bulkChangeCount = computed(() => {
  if (!bulkAction.value) return 0
  const { role, grant } = bulkAction.value
  return bulkTargets.value.filter(u => !isSelf(u) && hasRole(u, role) !== grant).length
})

const openBulkDialog = (action) => {
  bulkAction.value = action
  bulkDialog.value = true
}

const executeBulk = async () => {
  const action = bulkAction.value
  const ids = bulkTargets.value.filter(u => !isSelf(u)).map(u => u.id)
  if (!action || !ids.length) {
    bulkDialog.value = false
    return
  }

  bulkSubmitting.value = true
  try {
    const response = await api.put(`/api/admin/users/bulk-role/${action.role}`, {
      user_ids: ids,
      grant: action.grant,
    })
    for (const updated of response.data.data ?? []) {
      updateUserInList(updated)
    }
    const changed = response.data.changed ?? 0
    notificationStore.showSuccess(
      `${action.grant ? 'Granted' : 'Revoked'} ${action.feature} for ${changed} ${changed === 1 ? 'user' : 'users'}.`,
    )
    bulkDialog.value = false
  } catch (error) {
    // The api interceptor already shows the error to the admin.
    console.error(`Error bulk-updating ${action.role}:`, error)
  } finally {
    bulkSubmitting.value = false
  }
}

let searchTimer
watch(search, (value) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { appliedSearch.value = value ?? '' }, 250)
})
onBeforeUnmount(() => clearTimeout(searchTimer))

const isSelf = (user) => {
  return appStore.user?.id === user.id
}

const hasRole = (user, slug) => {
  return user.roles && user.roles.some(r => r.slug === slug)
}

const fetchUsers = async () => {
  loading.value = true
  try {
    const response = await api.get('/api/admin/users')
    users.value = (response.data.data || response.data).map(user => ({
      ...user,
      loadingRole: null,
      loadingDelete: false,
    }))
  } catch (error) {
    console.error('Error fetching users:', error)
  } finally {
    loading.value = false
  }
}

// Deletion State
const deleteDialog = ref(false)
const userToDelete = ref(null)

const confirmDelete = (user) => {
  userToDelete.value = user
  deleteDialog.value = true
}

const cancelDelete = () => {
  deleteDialog.value = false
  userToDelete.value = null
}

const executeDelete = async () => {
  if (!userToDelete.value) return

  const user = userToDelete.value
  user.loadingDelete = true
  deleteDialog.value = false

  try {
    await api.delete(`/api/users/${user.id}`)
    users.value = users.value.filter(u => u.id !== user.id)
  } catch (error) {
    console.error(`Error deleting user ${user.id}:`, error)
    user.loadingDelete = false
  } finally {
    userToDelete.value = null
  }
}

const updateUserInList = (updatedUser) => {
  const index = users.value.findIndex(u => u.id === updatedUser.id)
  if (index !== -1) {
    users.value[index] = {
      ...updatedUser,
      loadingRole: null,
      loadingDelete: false
    }
  }
}

// Merge Duplicate Account State
const mergeDialog = ref(false)
const mergeSourceId = ref(null)
const mergeTargetId = ref(null)
const mergePreview = ref(null)
const mergePreviewLoading = ref(false)
const mergeSubmitting = ref(false)
const mergeError = ref('')

const mergePreviewRows = [
  { key: 'trips_count', label: 'Trips' },
  { key: 'clubs_count', label: 'Clubs' },
  { key: 'medals_count', label: 'Medals' },
  { key: 'roles_count', label: 'Roles' },
  { key: 'bookings_count', label: 'Bookings' },
  { key: 'callouts_count', label: 'Callouts' },
  { key: 'collections_count', label: 'Collections' },
]

// Users selectable for the "other side" of the merge — excludes whichever
// account is already picked for the opposite role.
const mergeableUsers = (excludeId) => users.value.filter(u => u.id !== excludeId)

const openMergeDialog = (user) => {
  mergeSourceId.value = user.id
  mergeTargetId.value = null
  mergePreview.value = null
  mergeError.value = ''
  mergeDialog.value = true
}

const onMergeDialogToggle = (isOpen) => {
  if (!isOpen) {
    mergeSourceId.value = null
    mergeTargetId.value = null
    mergePreview.value = null
    mergeError.value = ''
  }
}

const swapMergeSides = () => {
  const previousSource = mergeSourceId.value
  mergeSourceId.value = mergeTargetId.value
  mergeTargetId.value = previousSource
  fetchMergePreview()
}

const fetchMergePreview = async () => {
  mergePreview.value = null
  mergeError.value = ''

  if (!mergeSourceId.value || !mergeTargetId.value || mergeSourceId.value === mergeTargetId.value) {
    return
  }

  mergePreviewLoading.value = true
  try {
    const response = await api.get(`/api/admin/users/${mergeTargetId.value}/merge-preview`, {
      params: { source_id: mergeSourceId.value },
      suppressErrorNotification: true,
    })
    mergePreview.value = response.data
  } catch (error) {
    mergeError.value = error.response?.data?.error || error.response?.data?.message || 'Could not load merge preview.'
  } finally {
    mergePreviewLoading.value = false
  }
}

const executeMerge = async () => {
  if (!mergeSourceId.value || !mergeTargetId.value) return

  mergeSubmitting.value = true
  mergeError.value = ''
  try {
    const response = await api.post(`/api/admin/users/${mergeTargetId.value}/merge`, {
      source_id: mergeSourceId.value,
    }, { suppressErrorNotification: true })

    users.value = users.value.filter(u => u.id !== mergeSourceId.value)
    updateUserInList(response.data.data || response.data)
    notificationStore.showSuccess(response.data.message || 'Accounts merged successfully.')
    mergeDialog.value = false
  } catch (error) {
    mergeError.value = error.response?.data?.error || error.response?.data?.message || 'Merge failed. Please try again.'
  } finally {
    mergeSubmitting.value = false
  }
}

const toggleRole = async (user, roleSlug) => {
  if (isSelf(user)) return
  user.loadingRole = roleSlug
  try {
    const response = await api.put(`/api/admin/users/${user.id}/toggle-role/${roleSlug}`)
    updateUserInList(response.data.data || response.data)
  } catch (error) {
    console.error(`Error toggling role ${roleSlug} for user ${user.id}:`, error)

    let message = `Error toggling role ${roleSlug}`
    if (error.body && error.body.message) {
      message = error.body.message
    } else if (error.body && error.body.errors) {
      // Handle Laravel validation errors structure
      const firstError = Object.values(error.body.errors)[0]
      if (Array.isArray(firstError) && firstError.length > 0) {
        message = firstError[0]
      }
    }

    notificationStore.showError(message)
    user.loadingRole = null
  }
}

const approveMembership = async (user, club) => {
  loading.value = true
  try {
    const response = await api.put(`/api/admin/clubs/${club.slug}/members/${user.id}/approve`)
    updateUserInList(response.data.data || response.data)
  } catch (error) {
    console.error(`Error approving membership for user ${user.id} in club ${club.slug}:`, error)

    let message = `Error approving membership`
    if (error.body && error.body.message) {
      message = error.body.message
    }

    notificationStore.showError(message)
  } finally {
    loading.value = false
  }
}


const handleRowClick = (event, { item }) => {
  const targetUser = item

  let target = event.target
  while (target && target !== event.currentTarget) {
    if (target.tagName === 'BUTTON' || target.classList.contains('v-icon') || target.classList.contains('v-chip')) {
      return
    }
    target = target.parentNode
  }

  router.push(`/profile/${targetUser.id}`)
}

onMounted(() => {
  if (currentRoute.query.search) {
    search.value = Array.isArray(currentRoute.query.search) ? currentRoute.query.search[0] : String(currentRoute.query.search)
    appliedSearch.value = search.value
  }
  if (currentRoute.query.club) {
    clubFilter.value = Array.isArray(currentRoute.query.club) ? currentRoute.query.club[0] : String(currentRoute.query.club)
  }
  fetchUsers()
})
</script>

<style scoped>
.v-data-table :deep(tbody tr) {
  cursor: pointer;
}
</style>
