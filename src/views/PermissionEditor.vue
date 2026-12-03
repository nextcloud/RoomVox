<template>
    <div class="permission-editor">
        <div class="permission-editor__header">
            <NcButton variant="tertiary" @click="$emit('back')">
                <template #icon>
                    <ArrowLeft :size="20" />
                </template>
                {{ t('roomvox', 'Back') }}
            </NcButton>
            <!-- TRANSLATORS Heading; {name} is the name of a room or room group -->
            <h2>{{ t('roomvox', 'Permissions: {name}', { name: target.name }, asText) }}</h2>
        </div>

        <NcNoteCard v-if="targetType === 'group'" type="info" class="permission-editor__info">
            {{ t('roomvox', 'These permissions apply to all rooms in this group. Individual rooms can have additional permissions on top of these.') }}
        </NcNoteCard>

        <NcNoteCard v-if="targetType === 'room' && target.groupId" type="info" class="permission-editor__info">
            {{ t('roomvox', 'This room inherits permissions from its group (shown as "inherited" below). You can add room-specific permissions that will be merged with the inherited ones.') }}
        </NcNoteCard>

        <div v-if="loading" class="permission-editor__loading">
            <NcLoadingIcon :size="44" />
        </div>

        <div v-else class="permission-editor__sections">
            <div v-for="role in roles" :key="role.key" class="permission-section">
                <h3>{{ role.label }}</h3>
                <p class="section-description">{{ role.description }}</p>

                <div v-if="hasGroupPermissions && groupPermissions[role.key].length > 0"
                     class="inherited-entries">
                    <!-- TRANSLATORS Label above the permissions that come from the room group -->
                    <div class="inherited-label">{{ t('roomvox', 'Inherited from group') }}</div>
                    <div v-for="(entry, index) in groupPermissions[role.key]"
                         :key="'inherited-' + index"
                         class="permission-entry permission-entry--inherited">
                        <AccountGroup :size="16" />
                        <span class="entry-name">{{ entry.id }}</span>
                        <!-- TRANSLATORS Badge next to a permission that comes from the room group; keep it short -->
                        <span class="inherited-badge">{{ t('roomvox', 'inherited') }}</span>
                    </div>
                </div>

                <div class="permission-entries">
                    <div v-for="(entry, index) in permissions[role.key]"
                         :key="index"
                         class="permission-entry">
                        <AccountGroup :size="16" />
                        <span class="entry-name">{{ entry.id }}</span>
                        <NcButton v-if="!readOnly"
                                  variant="tertiary"
                                  :aria-label="// TRANSLATORS Accessible name of the button that takes a user or group off this role (icon only); {name} is the user or group; read by screen readers
                                      t('roomvox', 'Remove {name}', { name: entry.id }, asText)"
                                  @click="removeEntry(role.key, index)">
                            <template #icon>
                                <Close :size="20" />
                            </template>
                        </NcButton>
                    </div>

                    <div v-if="permissions[role.key].length === 0 && !(hasGroupPermissions && groupPermissions[role.key].length > 0)" class="no-entries">
                        {{ role.empty }}
                    </div>
                </div>

                <div v-if="!readOnly" class="add-entry">
                    <NcTextField
                        v-model="searchQueries[role.key]"
                        :placeholder="// TRANSLATORS Placeholder of the search field for Nextcloud groups
                            t('roomvox', 'Search groups …')"
                        @update:model-value="onSearch(role.key)" />
                    <div v-if="searchResults[role.key]?.length > 0" class="search-results">
                        <div v-for="result in searchResults[role.key]"
                             :key="result.type + '-' + result.id"
                             class="search-result"
                             @click="addEntry(role.key, result)">
                            <AccountGroup :size="16" />
                            <span>{{ result.label }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div v-if="!readOnly" class="form-actions">
                <NcButton variant="primary" @click="save" :disabled="saving">
                    {{ saving
                        // TRANSLATORS Button text while saving
                        ? t('roomvox', 'Saving …')
                        // TRANSLATORS Button
                        : t('roomvox', 'Save permissions') }}
                </NcButton>
            </div>
        </div>

        <NcNoteCard v-if="saved" type="success">
            {{ t('roomvox', 'Permissions saved') }}
        </NcNoteCard>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { t, asText } from '../l10n.js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import Close from 'vue-material-design-icons/Close.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'

import {
    getPermissions, setPermissions,
    getGroupPermissions, setGroupPermissions,
    searchSharees,
} from '../services/api.js'

const props = defineProps({
    target: { type: Object, required: true },
    targetType: { type: String, default: 'room' }, // 'room' or 'group'
    readOnly: { type: Boolean, default: false },
})

defineEmits(['back'])

const roles = computed(() => [
    // One full sentence per role for the empty state: a role name dropped
    // into "No {role} configured" cannot take the case, gender and
    // capitalization other languages need.
    {
        key: 'viewers',
        // TRANSLATORS Role heading: groups that can see the room
        label: t('roomvox', 'Viewers'),
        description: t('roomvox', 'Groups that can see the room in their calendar, but cannot book.'),
        // TRANSLATORS Empty state of the Viewers role
        empty: t('roomvox', 'No viewers configured'),
    },
    {
        key: 'bookers',
        // TRANSLATORS Role heading: groups that can book the room
        label: t('roomvox', 'Bookers'),
        description: t('roomvox', 'Groups that can see and book the room. Bookings follow the auto-accept or approval workflow.'),
        // TRANSLATORS Empty state of the Bookers role
        empty: t('roomvox', 'No bookers configured'),
    },
    {
        key: 'managers',
        // TRANSLATORS Role heading: groups that manage the room
        label: t('roomvox', 'Managers'),
        description: t('roomvox', 'Groups that can see, book, and manage the room. Members receive approval requests and can accept/decline bookings.'),
        // TRANSLATORS Empty state of the Managers role
        empty: t('roomvox', 'No managers configured'),
    },
])

const loading = ref(true)
const saving = ref(false)
const saved = ref(false)
const permissions = reactive({ viewers: [], bookers: [], managers: [] })
const groupPermissions = reactive({ viewers: [], bookers: [], managers: [] })
const hasGroupPermissions = ref(false)
const searchQueries = reactive({ viewers: '', bookers: '', managers: '' })
const searchResults = reactive({ viewers: [], bookers: [], managers: [] })

let searchTimeouts = {}

const loadPermissions = async () => {
    loading.value = true
    try {
        if (props.readOnly && props.target.groupId) {
            // Read-only mode: show group permissions (what this room inherits)
            const response = await getGroupPermissions(props.target.groupId)
            Object.assign(permissions, response.data)
        } else {
            const fetcher = props.targetType === 'group' ? getGroupPermissions : getPermissions
            const response = await fetcher(props.target.id)
            Object.assign(permissions, response.data)
        }

        // Also load inherited group permissions when editing a room in a group
        if (props.targetType === 'room' && props.target.groupId && !props.readOnly) {
            const groupResponse = await getGroupPermissions(props.target.groupId)
            Object.assign(groupPermissions, groupResponse.data)
            hasGroupPermissions.value = groupResponse.data.viewers.length > 0
                || groupResponse.data.bookers.length > 0
                || groupResponse.data.managers.length > 0
        }
    } catch (e) {
        showError(t('roomvox', 'Failed to load permissions'))
    } finally {
        loading.value = false
    }
}

const onSearch = (role) => {
    clearTimeout(searchTimeouts[role])
    searchTimeouts[role] = setTimeout(async () => {
        const query = searchQueries[role]
        if (query.length < 2) {
            searchResults[role] = []
            return
        }
        try {
            const response = await searchSharees(query)
            // Filter out already added entries
            searchResults[role] = response.data.filter(r =>
                !permissions[role].some(e => e.type === r.type && e.id === r.id)
            )
        } catch (e) {
            searchResults[role] = []
        }
    }, 300)
}

const addEntry = (role, result) => {
    permissions[role].push({ type: result.type, id: result.id })
    searchQueries[role] = ''
    searchResults[role] = []
}

const removeEntry = (role, index) => {
    permissions[role].splice(index, 1)
}

const save = async () => {
    saving.value = true
    try {
        const saver = props.targetType === 'group' ? setGroupPermissions : setPermissions
        await saver(props.target.id, {
            viewers: permissions.viewers,
            bookers: permissions.bookers,
            managers: permissions.managers,
        })
        saved.value = true
        // TRANSLATORS Confirmation message
        showSuccess(t('roomvox', 'Permissions saved'))
        setTimeout(() => { saved.value = false }, 3000)
    } catch (e) {
        showError(t('roomvox', 'Failed to save permissions'))
    } finally {
        saving.value = false
    }
}

onMounted(loadPermissions)
</script>

<style scoped>
.permission-editor__header {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 24px;
}

.permission-editor__header h2 {
    font-size: 20px;
    font-weight: 700;
}

.permission-editor__info {
    margin-bottom: 16px;
}

.permission-editor__loading {
    display: flex;
    justify-content: center;
    padding: 60px;
}

.permission-section {
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    padding: 24px;
    margin-bottom: 16px;
}

.permission-section h3 {
    font-size: 17px;
    font-weight: 700;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--color-border);
    margin-bottom: 4px;
}

.section-description {
    color: var(--color-text-maxcontrast);
    margin-bottom: 16px;
    font-size: 13px;
}

.permission-entries {
    margin-bottom: 16px;
}

.permission-entry {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    border-radius: var(--border-radius);
    margin-bottom: 4px;
}

.permission-entry:hover {
    background: var(--color-background-hover);
}

.entry-name {
    flex: 1;
    font-weight: 500;
}

.inherited-entries {
    margin-bottom: 8px;
    padding-bottom: 8px;
    border-bottom: 1px dashed var(--color-border);
}

.inherited-label {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    margin-bottom: 4px;
    font-style: italic;
}

.permission-entry--inherited {
    opacity: 0.65;
}

.inherited-badge {
    font-size: 11px;
    color: var(--color-text-maxcontrast);
    background: var(--color-background-dark);
    padding: 1px 6px;
    border-radius: 10px;
}

.no-entries {
    color: var(--color-text-maxcontrast);
    font-style: italic;
    padding: 8px;
}

.add-entry {
    position: relative;
}

.search-results {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
    z-index: 100;
    max-height: 200px;
    overflow-y: auto;
}

.search-result {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    cursor: pointer;
}

.search-result:hover {
    background: var(--color-background-hover);
}

.form-actions {
    margin-top: 4px;
}
</style>
