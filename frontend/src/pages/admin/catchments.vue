<template>
  <v-container fluid>
    <v-row>
      <v-col cols="12" class="d-flex align-center">
        <h1 class="text-headline-large">Catchments</h1>
        <v-spacer />
        <v-btn color="primary" :prepend-icon="mdiPlus" @click="openCreateDialog">
          New Catchment
        </v-btn>
      </v-col>
    </v-row>

    <v-card>
      <v-data-table
        :headers="headers"
        :items="catchments"
        :loading="loading"
        :hide-default-footer="true"
        :items-per-page="-1"
        class="elevation-1"
      >
        <template #item.gauges="{ item }">
          {{ item.gauges ? item.gauges.length : 0 }} gauges
        </template>
        
        <template #item.cave_systems_count="{ item }">
          <router-link :to="`/caves?catchment=${item.id}`" class="text-decoration-none">
            <v-chip size="small" :color="item.cave_systems_count > 0 ? 'info' : 'default'" class="cursor-pointer">
              {{ item.cave_systems_count }}
            </v-chip>
          </router-link>
        </template>

        <template #item.actions="{ item }">
          <v-icon size="small" class="me-2" :icon="mdiPencil" @click="editItem(item)" />
          <v-icon size="small" color="error" :disabled="item.cave_systems_count > 0" :icon="mdiDelete" @click="deleteItem(item)" />
        </template>
      </v-data-table>
    </v-card>

    <!-- Dialog -->
    <v-dialog v-model="dialog" max-width="800px">
      <v-card>
        <v-card-title>
          <span class="text-headline-small">{{ editedIndex === -1 ? 'New Catchment' : 'Edit Catchment' }}</span>
        </v-card-title>

        <v-card-text>
          <v-container>
            <v-row>
              <v-col cols="12" md="6">
                <v-text-field
                  v-model="editedItem.name"
                  label="Name"
                  required
                />
              </v-col>
              <v-col cols="12" md="6">
                <v-text-field
                  v-model="editedItem.reference_id"
                  label="Reference ID"
                  hint="Unique alphanumeric ID"
                  persistent-hint
                  required
                />
              </v-col>
              
              <v-col cols="12">
                <div class="d-flex align-center mb-2">
                  <h3 class="text-body-large">Gauges</h3>
                  <v-spacer />
                  <v-btn size="small" variant="text" :prepend-icon="mdiPlus" @click="addGauge">Add Gauge</v-btn>
                </div>
                
                <div v-for="(gauge, index) in editedItem.gauges" :key="index" class="d-flex align-center gap-4 mb-2">
                  <v-text-field
                    v-model="gauge.name"
                    label="Gauge Name"
                    density="compact"
                    hide-details
                    class="mr-2"
                    style="max-width: 200px;"
                  />
                  <v-select
                    v-model="gauge.type"
                    :items="['river', 'rain']"
                    label="Type"
                    density="compact"
                    hide-details
                    class="mr-2"
                    style="max-width: 120px;"
                  />
                  <v-select
                    v-model="gauge.source"
                    :items="gaugeSources"
                    label="Source"
                    density="compact"
                    hide-details
                    class="mr-2"
                    style="max-width: 170px;"
                  />
                  <template v-if="gauge.source === 'nrw'">
                    <v-text-field v-model="gauge.station_id" label="NRW Station" density="compact" hide-details class="mr-2" />
                    <v-text-field v-model="gauge.parameter_id" label="Parameter ID" density="compact" hide-details class="mr-2" />
                  </template>
                  <template v-else-if="gauge.source === 'thingspeak'">
                    <v-text-field v-model="gauge.channel_id" label="Channel" density="compact" hide-details class="mr-2" />
                    <v-text-field v-model.number="gauge.field" label="Field" type="number" density="compact" hide-details class="mr-2" style="max-width: 80px;" />
                    <v-text-field v-model.number="gauge.scale" label="Scale" type="number" density="compact" hide-details class="mr-2" style="max-width: 90px;" />
                  </template>
                  <template v-else>
                    <v-text-field
                      v-if="!gauge.type || gauge.type === 'river'"
                      v-model="gauge.rloi_id"
                      label="RLOI ID"
                      density="compact"
                      hide-details
                      class="mr-2"
                      type="number"
                    />
                    <v-text-field
                      v-if="gauge.type === 'rain'"
                      v-model="gauge.station_id"
                      label="Station ID"
                      density="compact"
                      hide-details
                      class="mr-2"
                    />
                  </template>
                  <v-btn :icon="mdiDelete" size="small" variant="text" color="error" @click="removeGauge(index)" />
                </div>
                <div v-if="!editedItem.gauges || editedItem.gauges.length === 0" class="text-body-small text-grey font-italic">
                  No gauges added yet.
                </div>
              </v-col>
            </v-row>
          </v-container>
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn color="blue-darken-1" variant="text" @click="close">Cancel</v-btn>
          <v-btn color="blue-darken-1" variant="text" @click="save">Save</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
    
    <!-- Delete Confirmation -->
    <v-dialog v-model="dialogDelete" max-width="500px">
      <v-card>
        <v-card-title class="text-headline-small">Delete Catchment?</v-card-title>
        <v-card-text>Are you sure you want to delete this catchment? This action cannot be undone.</v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn color="blue-darken-1" variant="text" @click="closeDelete">Cancel</v-btn>
          <v-btn color="error" variant="text" @click="deleteItemConfirm">OK</v-btn>
          <v-spacer />
        </v-card-actions>
      </v-card>
    </v-dialog>
    
    <v-snackbar v-model="snackbar" :color="snackbarColor" timeout="3000">
      {{ snackbarText }}
    </v-snackbar>
  </v-container>
</template>

<script setup>
import { mdiDelete, mdiPencil, mdiPlus } from '@mdi/js'
import { ref, reactive, onMounted, computed } from 'vue'
import { api } from '@/plugins/api'

const loading = ref(false)
const catchments = ref([])
const dialog = ref(false)
const dialogDelete = ref(false)
const editedIndex = ref(-1)

const snackbar = ref(false)
const snackbarText = ref('')
const snackbarColor = ref('success')

const headers = [
  { title: 'Name', align: 'start', key: 'name' },
  { title: 'Reference ID', key: 'reference_id' },
  { title: 'Gauges', key: 'gauges', sortable: false },
  { title: 'Cave Systems', key: 'cave_systems_count' },
  { title: 'Actions', key: 'actions', sortable: false, align: 'end' },
]

const defaultItem = {
  name: '',
  reference_id: '',
  gauges: []
}

const editedItem = ref({ ...defaultItem })

onMounted(() => {
  fetchCatchments()
})

const generateReferenceId = () => {
  return Math.random().toString(36).substring(2, 8).toUpperCase()
}

const fetchCatchments = async () => {
  loading.value = true
  try {
    const response = await api.get('/api/admin/catchments')
    catchments.value = response.data.data
  } catch (error) {
    console.error(error)
    showSnackbar('Error fetching catchments', 'error')
  } finally {
    loading.value = false
  }
}

const openCreateDialog = () => {
  editedIndex.value = -1
  editedItem.value = JSON.parse(JSON.stringify(defaultItem))
  editedItem.value.reference_id = generateReferenceId()
  dialog.value = true
}

const editItem = (item) => {
  editedIndex.value = catchments.value.indexOf(item)
  editedItem.value = JSON.parse(JSON.stringify(item))
  // Ensure gauges is array
  if (!editedItem.value.gauges) editedItem.value.gauges = []
  dialog.value = true
}

const deleteItem = (item) => {
  editedIndex.value = catchments.value.indexOf(item)
  editedItem.value = { ...item }
  dialogDelete.value = true
}

const deleteItemConfirm = async () => {
  try {
    await api.delete(`/api/admin/catchments/${editedItem.value.id}`)
    catchments.value.splice(editedIndex.value, 1)
    showSnackbar('Catchment deleted successfully')
  } catch (e) {
    const message = e.response?.data?.message || 'Error deleting catchment'
    showSnackbar(message, 'error')
  }
  closeDelete()
}

const close = () => {
  dialog.value = false
  editedItem.value = { ...defaultItem }
  editedIndex.value = -1
}

const closeDelete = () => {
  dialogDelete.value = false
  editedItem.value = { ...defaultItem }
  editedIndex.value = -1
}

const save = async () => {
  const method = editedIndex.value > -1 ? 'put' : 'post'
  const url = editedIndex.value > -1
    ? `/api/admin/catchments/${editedItem.value.id}`
    : '/api/admin/catchments'

  try {
    const response = await api[method](url, editedItem.value)
    const json = response.data
    if (editedIndex.value > -1) {
      Object.assign(catchments.value[editedIndex.value], json.data)
    } else {
      // For new items, we might need a refresh to get the count or just push 
      json.data.cave_systems_count = 0
      catchments.value.push(json.data)
    }
    showSnackbar('Catchment saved successfully')
    close()
  } catch (e) {
    const message = e.response?.data?.message || 'Error saving catchment'
    showSnackbar(message, 'error')
  }
}

// EA gauges are stored without a source; NRW and ThingSpeak ones name theirs.
const gaugeSources = [
  { title: 'Environment Agency', value: null },
  { title: 'NRW (Wales)', value: 'nrw' },
  { title: 'ThingSpeak sensor', value: 'thingspeak' },
]

const addGauge = () => {
  editedItem.value.gauges.push({ name: '', rloi_id: '', type: 'river' })
}

const removeGauge = (index) => {
  editedItem.value.gauges.splice(index, 1)
}

const showSnackbar = (text, color = 'success') => {
  snackbarText.value = text
  snackbarColor.value = color
  snackbar.value = true
}
</script>
