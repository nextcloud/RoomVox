<template>
    <div class="room-list">
        <div class="room-list__header">
            <h2>{{ t('roomvox', 'Rooms') }}</h2>
            <div class="header-actions">
                <NcTextField
                    v-model="searchQuery"
                    :label="// TRANSLATORS Label of the room search field
                        t('roomvox', 'Search rooms …')"
                    class="search-field"
                    trailing-button-icon="close"
                    :show-trailing-button="searchQuery !== ''"
                    @trailing-button-click="searchQuery = ''" />
                <NcButton variant="secondary" @click="$emit('create-group')">
                    <template #icon>
                        <FolderPlus :size="20" />
                    </template>
                    <!-- TRANSLATORS Button: create a room group -->
                    {{ t('roomvox', 'New group') }}
                </NcButton>
                <NcButton variant="primary" @click="$emit('create')">
                    <template #icon>
                        <Plus :size="20" />
                    </template>
                    {{ t('roomvox', 'New room') }}
                </NcButton>
            </div>
        </div>

        <NcEmptyContent
            v-if="!loading && rooms.length === 0"
            :name="// TRANSLATORS Empty state heading
                t('roomvox', 'No rooms configured')"
            :description="t('roomvox', 'Create your first room to get started')">
            <template #icon>
                <DoorOpen :size="64" />
            </template>
            <template #action>
                <NcButton variant="primary" @click="$emit('create')">
                    {{ t('roomvox', 'New room') }}
                </NcButton>
            </template>
        </NcEmptyContent>

        <div v-if="loading" class="room-list__loading">
            <NcLoadingIcon :size="44" />
        </div>

        <NcEmptyContent
            v-if="!loading && rooms.length > 0 && visibleGroupCount === 0 && filteredUngroupedRooms.length === 0"
            :name="// TRANSLATORS Empty state heading after a search
                t('roomvox', 'No matching rooms')"
            :description="t('roomvox', 'Try a different search query')">
            <template #icon>
                <Magnify :size="64" />
            </template>
        </NcEmptyContent>

        <div v-if="!loading && (visibleGroupCount > 0 || filteredUngroupedRooms.length > 0)" class="room-list__groups">
            <!-- Grouped rooms -->
            <div v-for="group in sortedGroups"
                 :key="group.id"
                 class="room-group"
                 :class="{ 'room-group--empty': groupedRooms[group.id]?.length === 0 }">
                <div class="room-group__header">
                    <button type="button"
                        class="room-group__toggle"
                        :aria-expanded="expandedGroups.has(group.id) ? 'true' : 'false'"
                        @click="toggleGroup(group.id)">
                        <ChevronRight v-if="!expandedGroups.has(group.id)" :size="20" class="chevron" />
                        <ChevronDown v-else :size="20" class="chevron" />
                        <FolderMultiple :size="18" />
                        <span class="room-group__name">{{ group.name }}</span>
                        <NcCounterBubble v-if="filteredGroupRooms(group.id).length > 0" class="room-group__count" :count="filteredGroupRooms(group.id).length" />
                        <span class="room-group__spacer" />
                    </button>
                    <div class="room-group__actions">
                        <NcActions :aria-label="// TRANSLATORS Accessible name of the actions menu button; {name} is a room group name; read by screen readers
                            t('roomvox', 'Actions for group {name}', { name: group.name }, asText)">
                            <NcActionButton @click="$emit('edit-group', group)">
                                <template #icon>
                                    <Pencil :size="20" />
                                </template>
                                <!-- TRANSLATORS Menu item -->
                                {{ t('roomvox', 'Edit group') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                </div>

                <div v-if="expandedGroups.has(group.id) && filteredGroupRooms(group.id).length > 0"
                     class="room-group__body">
                    <div class="room-list__card">
                        <table class="room-list__table">
                            <colgroup>
                                <col class="col-name">
                                <col class="col-nr">
                                <col class="col-type">
                                <col class="col-address">
                                <col class="col-capacity">
                                <col class="col-auto">
                                <col class="col-status">
                                <col class="col-actions">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th :aria-sort="ariaSort('name')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('name')">
                                            {{ t('roomvox', 'Name') }}
                                            <ChevronUp v-if="sortBy === 'name' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'name' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('roomNumber')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('roomNumber')">
                                            <!-- TRANSLATORS Column heading in the room list: the room number, abbreviated -->
                                            {{ t('roomvox', 'Room nr.') }}
                                            <ChevronUp v-if="sortBy === 'roomNumber' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'roomNumber' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('roomType')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('roomType')">
                                            {{ t('roomvox', 'Type') }}
                                            <ChevronUp v-if="sortBy === 'roomType' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'roomType' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('address')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('address')">
                                            <!-- TRANSLATORS Column header -->
                                            {{ t('roomvox', 'Address') }}
                                            <ChevronUp v-if="sortBy === 'address' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'address' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('capacity')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('capacity')">
                                            {{ t('roomvox', 'Capacity') }}
                                            <ChevronUp v-if="sortBy === 'capacity' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'capacity' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <!-- TRANSLATORS Column header: bookings are accepted without approval -->
                                    <th>{{ t('roomvox', 'Auto-accept') }}</th>
                                    <th>{{ t('roomvox', 'Status') }}</th>
                                    <th class="th-actions">{{ t('roomvox', 'Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="room in sortRooms(filteredGroupRooms(group.id))"
                                    :key="room.id"
                                    class="room-list__row"
                                    @click="$emit('select', room)">
                                    <td class="room-name">
                                        <span class="room-name__inner">
                                            <DoorOpen :size="16" />
                                            <span>{{ room.name }}</span>
                                        </span>
                                    </td>
                                    <td>{{ room.roomNumber || '—' }}</td>
                                    <td>{{ formatRoomType(room.roomType) }}</td>
                                    <td>{{ formatAddress(room.address) }}</td>
                                    <td>{{ room.capacity || '—' }}</td>
                                    <td>
                                        <NcChip
                                            :text="room.autoAccept
                                                // TRANSLATORS Value in the Auto-accept column
                                                ? t('roomvox', 'Yes')
                                                // TRANSLATORS Value in the Auto-accept column
                                                : t('roomvox', 'No')"
                                            :variant="room.autoAccept ? 'success' : 'secondary'"
                                            no-close />
                                    </td>
                                    <td>
                                        <NcChip
                                            :text="room.active
                                                // TRANSLATORS Room status badge
                                                ? t('roomvox', 'Active')
                                                // TRANSLATORS Room status badge
                                                : t('roomvox', 'Inactive')"
                                            :variant="room.active ? 'success' : 'warning'"
                                            no-close />
                                    </td>
                                    <td class="td-actions" @click.stop>
                                        <NcActions :aria-label="// TRANSLATORS Accessible name of the actions menu button; {name} is a room name; read by screen readers
                                            t('roomvox', 'Actions for room {name}', { name: room.name }, asText)">
                                            <NcActionButton @click="$emit('select', room)">
                                                <template #icon>
                                                    <Pencil :size="20" />
                                                </template>
                                                <!-- TRANSLATORS Menu item (verb) -->
                                                {{ t('roomvox', 'Edit') }}
                                            </NcActionButton>
                                            <NcActionButton v-for="groupOption in moveToGroupOptions(room)"
                                                :key="groupOption.id ?? 'none'"
                                                @click="handleMoveToGroup(room, groupOption.id)">
                                                <template #icon>
                                                    <Check v-if="groupOption.isCurrent" :size="20" />
                                                    <FolderMove v-else :size="20" />
                                                </template>
                                                {{ groupOption.label }}
                                            </NcActionButton>
                                        </NcActions>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div v-if="expandedGroups.has(group.id) && filteredGroupRooms(group.id).length === 0"
                     class="room-group__empty">
                    {{ t('roomvox', 'No rooms in this group') }}
                </div>
            </div>

            <!-- Ungrouped rooms -->
            <div v-if="filteredUngroupedRooms.length > 0" class="room-group room-group--ungrouped">
                <div class="room-group__header">
                    <button type="button"
                        class="room-group__toggle"
                        :aria-expanded="expandedGroups.has('__ungrouped') ? 'true' : 'false'"
                        @click="toggleGroup('__ungrouped')">
                        <ChevronRight v-if="!expandedGroups.has('__ungrouped')" :size="20" class="chevron" />
                        <ChevronDown v-else :size="20" class="chevron" />
                        <FolderMultiple :size="18" />
                        <!-- TRANSLATORS Heading above rooms that belong to no room group -->
                        <span class="room-group__name">{{ t('roomvox', 'Ungrouped rooms') }}</span>
                        <NcCounterBubble class="room-group__count" :count="filteredUngroupedRooms.length" />
                        <span class="room-group__spacer" />
                    </button>
                </div>

                <div v-if="expandedGroups.has('__ungrouped')" class="room-group__body">
                    <div class="room-list__card">
                        <table class="room-list__table">
                            <colgroup>
                                <col class="col-name">
                                <col class="col-nr">
                                <col class="col-type">
                                <col class="col-address">
                                <col class="col-capacity">
                                <col class="col-auto">
                                <col class="col-status">
                                <col class="col-actions">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th :aria-sort="ariaSort('name')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('name')">
                                            {{ t('roomvox', 'Name') }}
                                            <ChevronUp v-if="sortBy === 'name' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'name' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('roomNumber')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('roomNumber')">
                                            <!-- TRANSLATORS Column heading in the room list: the room number, abbreviated -->
                                            {{ t('roomvox', 'Room nr.') }}
                                            <ChevronUp v-if="sortBy === 'roomNumber' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'roomNumber' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('roomType')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('roomType')">
                                            {{ t('roomvox', 'Type') }}
                                            <ChevronUp v-if="sortBy === 'roomType' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'roomType' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('address')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('address')">
                                            {{ t('roomvox', 'Address') }}
                                            <ChevronUp v-if="sortBy === 'address' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'address' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th :aria-sort="ariaSort('capacity')">
                                        <NcButton variant="tertiary" class="th-sortable" @click="toggleSort('capacity')">
                                            {{ t('roomvox', 'Capacity') }}
                                            <ChevronUp v-if="sortBy === 'capacity' && sortDir === 'asc'" :size="14" />
                                            <ChevronDown v-else-if="sortBy === 'capacity' && sortDir === 'desc'" :size="14" />
                                        </NcButton>
                                    </th>
                                    <th>{{ t('roomvox', 'Auto-accept') }}</th>
                                    <th>{{ t('roomvox', 'Status') }}</th>
                                    <th class="th-actions">{{ t('roomvox', 'Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="room in sortRooms(filteredUngroupedRooms)"
                                    :key="room.id"
                                    class="room-list__row"
                                    @click="$emit('select', room)">
                                    <td class="room-name">
                                        <span class="room-name__inner">
                                            <DoorOpen :size="16" />
                                            <span>{{ room.name }}</span>
                                        </span>
                                    </td>
                                    <td>{{ room.roomNumber || '—' }}</td>
                                    <td>{{ formatRoomType(room.roomType) }}</td>
                                    <td>{{ formatAddress(room.address) }}</td>
                                    <td>{{ room.capacity || '—' }}</td>
                                    <td>
                                        <NcChip
                                            :text="room.autoAccept
                                                // TRANSLATORS Value in the Auto-accept column
                                                ? t('roomvox', 'Yes')
                                                // TRANSLATORS Value in the Auto-accept column
                                                : t('roomvox', 'No')"
                                            :variant="room.autoAccept ? 'success' : 'secondary'"
                                            no-close />
                                    </td>
                                    <td>
                                        <NcChip
                                            :text="room.active
                                                // TRANSLATORS Room status badge
                                                ? t('roomvox', 'Active')
                                                // TRANSLATORS Room status badge
                                                : t('roomvox', 'Inactive')"
                                            :variant="room.active ? 'success' : 'warning'"
                                            no-close />
                                    </td>
                                    <td class="td-actions" @click.stop>
                                        <NcActions :aria-label="t('roomvox', 'Actions for room {name}', { name: room.name }, asText)">
                                            <NcActionButton @click="$emit('select', room)">
                                                <template #icon>
                                                    <Pencil :size="20" />
                                                </template>
                                                {{ t('roomvox', 'Edit') }}
                                            </NcActionButton>
                                            <NcActionButton v-for="groupOption in moveToGroupOptions(room)"
                                                :key="groupOption.id ?? 'none'"
                                                @click="handleMoveToGroup(room, groupOption.id)">
                                                <template #icon>
                                                    <Check v-if="groupOption.isCurrent" :size="20" />
                                                    <FolderMove v-else :size="20" />
                                                </template>
                                                {{ groupOption.label }}
                                            </NcActionButton>
                                        </NcActions>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { t, asText } from '../l10n.js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import Plus from 'vue-material-design-icons/Plus.vue'
import FolderPlus from 'vue-material-design-icons/FolderPlus.vue'
import FolderMultiple from 'vue-material-design-icons/FolderMultiple.vue'
import DoorOpen from 'vue-material-design-icons/DoorOpen.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import FolderMove from 'vue-material-design-icons/FolderMove.vue'
import Check from 'vue-material-design-icons/Check.vue'
const props = defineProps({
    rooms: { type: Array, default: () => [] },
    roomGroups: { type: Array, default: () => [] },
    roomTypes: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
})

const formatRoomType = (type) => {
    const found = props.roomTypes.find(t => t.id === type)
    return found ? found.label : type || '—'
}

const formatAddress = (address) => {
    if (!address) return '—'
    // Strip leading/trailing commas and whitespace from address display
    const cleaned = address.replace(/^[\s,]+|[\s,]+$/g, '')
    return cleaned || '—'
}

const emit = defineEmits(['select', 'create', 'create-group', 'edit-group', 'group-permissions', 'refresh', 'move-to-group'])

const searchQuery = ref('')
const sortBy = ref('name')
const sortDir = ref('asc')
const expandedGroups = ref(new Set(['__ungrouped']))

// Expand all groups on load
const initExpanded = () => {
    props.roomGroups.forEach(g => expandedGroups.value.add(g.id))
}

// Watch for new groups being loaded
import { watch } from 'vue'
watch(() => props.roomGroups, () => {
    initExpanded()
}, { immediate: true })

const toggleGroup = (groupId) => {
    if (expandedGroups.value.has(groupId)) {
        expandedGroups.value.delete(groupId)
    } else {
        expandedGroups.value.add(groupId)
    }
}

// aria-sort on the sorted column; the chevron beside its name is only visual.
const ariaSort = (column) => sortBy.value === column
    ? (sortDir.value === 'asc' ? 'ascending' : 'descending')
    : 'none'

const toggleSort = (column) => {
    if (sortBy.value === column) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
    } else {
        sortBy.value = column
        sortDir.value = 'asc'
    }
}

const matchesSearch = (room) => {
    if (!searchQuery.value.trim()) return true
    const q = searchQuery.value.toLowerCase()
    return (room.name || '').toLowerCase().includes(q)
        || (room.roomNumber || '').toLowerCase().includes(q)
        || (room.address || '').toLowerCase().includes(q)
}

const groupedRooms = computed(() => {
    const map = {}
    props.roomGroups.forEach(g => { map[g.id] = [] })
    props.rooms.forEach(room => {
        if (room.groupId && map[room.groupId]) {
            map[room.groupId].push(room)
        }
    })
    return map
})

const ungroupedRooms = computed(() => {
    const groupIds = new Set(props.roomGroups.map(g => g.id))
    return props.rooms.filter(r => !r.groupId || !groupIds.has(r.groupId))
})

const filteredGroupRooms = (groupId) => {
    return (groupedRooms.value[groupId] || []).filter(matchesSearch)
}

const filteredUngroupedRooms = computed(() => {
    return ungroupedRooms.value.filter(matchesSearch)
})

const sortedGroups = computed(() => {
    return [...props.roomGroups].sort((a, b) =>
        (a.name || '').localeCompare(b.name || '')
    )
})

const visibleGroupCount = computed(() => {
    return sortedGroups.value.filter(g =>
        filteredGroupRooms(g.id).length > 0 || !searchQuery.value.trim()
    ).length
})

const sortRooms = (rooms) => {
    return [...rooms].sort((a, b) => {
        let aVal, bVal
        if (sortBy.value === 'capacity') {
            aVal = a.capacity || 0
            bVal = b.capacity || 0
        } else {
            aVal = (a[sortBy.value] || '').toLowerCase()
            bVal = (b[sortBy.value] || '').toLowerCase()
        }
        if (aVal < bVal) return sortDir.value === 'asc' ? -1 : 1
        if (aVal > bVal) return sortDir.value === 'asc' ? 1 : -1
        return 0
    })
}

const moveToGroupOptions = (room) => {
    const options = props.roomGroups.map(g => ({
        id: g.id,
        label: g.name,
        isCurrent: room.groupId === g.id
    }))
    // Add "No group" option
    options.push({
        id: null,
        label: t('roomvox', 'No group'),
        isCurrent: !room.groupId
    })
    return options
}

const handleMoveToGroup = (room, groupId) => {
    emit('move-to-group', { room, groupId })
}
</script>

<style scoped>
.room-list__header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 24px;
    flex-wrap: wrap;
    gap: 12px;
    min-width: 0;
}

.room-list__header h2 {
    font-size: 20px;
    font-weight: 700;
}

.header-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    flex-wrap: wrap;
}

.search-field {
    min-width: 120px;
    max-width: 250px;
    flex: 1;
}

.header-actions :deep(.button-vue) {
    flex-shrink: 0;
}

.room-list__loading {
    display: flex;
    justify-content: center;
    padding: 60px;
}

.room-list__groups {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.room-group {
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    overflow: hidden;
}

.room-group__header {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 16px;
    background: var(--color-background-dark);
    cursor: pointer;
    user-select: none;
}

.room-group__header:hover {
    background: var(--color-background-hover);
}

.chevron {
    flex-shrink: 0;
    color: var(--color-text-maxcontrast);
}

.room-group__name {
    font-weight: 600;
    font-size: 15px;
}

.room-group__count {
    flex-shrink: 0;
}

.room-group__spacer {
    flex: 1;
}

.room-group__actions {
    flex-shrink: 0;
}

.room-group__body .room-list__card {
    border: none;
    border-radius: 0;
}

.room-group__empty {
    padding: 16px 24px;
    color: var(--color-text-maxcontrast);
    font-style: italic;
}

.room-list__card {
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    overflow: hidden;
}

.room-list__table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    table-layout: fixed;
}

.room-list__table col.col-name { width: 20%; }
.room-list__table col.col-nr { width: 9%; }
.room-list__table col.col-type { width: 13%; }
.room-list__table col.col-address { width: 24%; }
.room-list__table col.col-capacity { width: 9%; }
.room-list__table col.col-auto { width: 10%; }
.room-list__table col.col-status { width: 9%; }
.room-list__table col.col-actions {
    /* The action menu's button plus the cell padding; a percentage made the
       column narrower than the button, and the cell's ellipsis showed "…"
       beside it. */
    width: calc(var(--default-clickable-area) + 4 * var(--default-grid-baseline));
}

/* Below roughly a tablet the eight percentage columns squeeze the room name
   into a few dozen pixels — measured at 390px wide: 78px of space for 300px of
   name. Give the table a floor width and let it scroll inside its own card
   instead, so the columns stay readable and the page itself never moves
   sideways. */
@media (max-width: 1024px) {
    .room-list__card {
        overflow-x: auto;
    }

    .room-list__table {
        min-width: 900px;
    }
}

.room-list__table th {
    text-align: start;
    padding: 12px;
    background: var(--color-background-dark);
    font-weight: var(--font-weight-element);
    color: var(--color-text-maxcontrast);
    font-size: var(--font-size-small);
    border-bottom: 1px solid var(--color-border);
    /* With table-layout: fixed a heading gets its column's width and no more;
       it wraps inside it instead of running into the next one (measured in
       Dutch: "Auto-accepteren" over "Status"). */
    white-space: normal;
    overflow-wrap: anywhere;
    hyphens: manual;
}

.th-sortable {
    min-width: 0;
}

/* The group toggle is a real button; core styles every <button>, so start
   from nothing and keep a visible focus ring. */
.room-group__toggle {
    all: unset;
    display: flex;
    flex: 1 1 auto;
    min-width: 0;
    align-items: center;
    gap: var(--default-grid-baseline);
    cursor: pointer;
}

.room-group__toggle:focus-visible {
    outline: 2px solid var(--color-main-text);
    outline-offset: 2px;
    border-radius: var(--border-radius);
}

.th-actions {
    width: 60px;
    text-align: center !important;
}

.room-list__table td {
    padding: 12px;
    border-bottom: 1px solid var(--color-border);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.room-list__row {
    cursor: pointer;
    transition: background-color 0.1s;
}

.room-list__row:hover {
    background-color: var(--color-background-hover);
}

.room-list__row:last-child td {
    border-bottom: none;
}

.td-actions {
    text-align: center;
    padding-inline: calc(2 * var(--default-grid-baseline)) !important;
    text-overflow: clip !important;
}

.room-name {
    font-weight: 500;
}

.room-name__inner {
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
</style>
