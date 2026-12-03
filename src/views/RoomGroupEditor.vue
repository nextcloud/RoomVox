<template>
    <div class="room-group-editor">
        <div class="room-group-editor__header">
            <NcButton variant="tertiary" @click="$emit('cancel')">
                <template #icon>
                    <ArrowLeft :size="20" />
                </template>
                {{ t('roomvox', 'Back') }}
            </NcButton>
            <h2>
                {{ creating
                    // TRANSLATORS Heading
                    ? t('roomvox', 'New room group')
                    // TRANSLATORS Heading
                    : t('roomvox', 'Edit room group') }}
            </h2>
        </div>

        <div class="room-group-editor__form">
            <div class="form-section">
                <h3>{{ t('roomvox', 'General') }}</h3>
                <div class="form-fields">
                    <NcTextField
                        :label="// TRANSLATORS Field label: name of the room group
                            t('roomvox', 'Group name')"
                        v-model="form.name"
                        :placeholder="// TRANSLATORS Placeholder: example room group name; may be replaced by a local example
                            t('roomvox', 'e.g. Floor 3')"
                        :error="!!errors.name"
                        :helper-text="errors.name"
                        required
                        @update:model-value="errors.name = ''" />
                    <NcTextArea
                        :label="t('roomvox', 'Description')"
                        v-model="form.description"
                        :placeholder="t('roomvox', 'Optional description')"
                        resize="vertical" />
                </div>
            </div>

            <div class="form-actions">
                <NcButton variant="primary" @click="save">
                    {{ creating
                        // TRANSLATORS Button: create a room group
                        ? t('roomvox', 'Create group')
                        // TRANSLATORS Button
                        : t('roomvox', 'Save changes') }}
                </NcButton>
                <NcButton variant="secondary" @click="$emit('cancel')">
                    {{ t('roomvox', 'Cancel') }}
                </NcButton>
                <NcButton
                    v-if="!creating"
                    variant="secondary"
                    @click="$emit('manage-permissions', group)">
                    {{ t('roomvox', 'Manage permissions') }}
                </NcButton>
                <NcButton
                    v-if="!creating"
                    variant="error"
                    @click="showDeleteDialog = true">
                    <!-- TRANSLATORS Button: delete a room group -->
                    {{ t('roomvox', 'Delete group') }}
                </NcButton>
            </div>
        </div>

        <NcDialog
            v-if="showDeleteDialog"
            :name="// TRANSLATORS Dialog title
                t('roomvox', 'Delete room group')"
            @closing="showDeleteDialog = false">
            <p>{{ t('roomvox', 'Are you sure you want to delete this room group? Rooms in this group will become ungrouped. This only works if no rooms are assigned.') }}</p>
            <template #actions>
                <NcButton variant="secondary" @click="showDeleteDialog = false">
                    {{ t('roomvox', 'Cancel') }}
                </NcButton>
                <NcButton variant="error" @click="showDeleteDialog = false; $emit('delete', group.id)">
                    {{ t('roomvox', 'Delete') }}
                </NcButton>
            </template>
        </NcDialog>
    </div>
</template>

<script setup>
import { ref, reactive, watch } from 'vue'
import { t } from '../l10n.js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'


const props = defineProps({
    group: { type: Object, default: null },
    creating: { type: Boolean, default: false },
})

const emit = defineEmits(['save', 'cancel', 'delete', 'manage-permissions'])

const showDeleteDialog = ref(false)

const form = reactive({
    name: '',
    description: '',
})

const errors = reactive({
    name: '',
})

watch(() => props.group, (group) => {
    if (group) {
        form.name = group.name || ''
        form.description = group.description || ''
    }
}, { immediate: true })

const save = () => {
    if (!form.name.trim()) {
        errors.name = t('roomvox', 'Group name is required')
        return
    }
    emit('save', { ...form })
}
</script>

<style scoped>
.room-group-editor__header {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 24px;
}

.room-group-editor__header h2 {
    font-size: 20px;
    font-weight: 700;
}

.form-section {
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    padding: 24px;
    margin-bottom: 16px;
}

.form-section h3 {
    font-size: 17px;
    font-weight: 700;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--color-border);
    margin-bottom: 16px;
}

.form-fields {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.form-actions {
    display: flex;
    gap: 12px;
    margin-top: 4px;
}
</style>
