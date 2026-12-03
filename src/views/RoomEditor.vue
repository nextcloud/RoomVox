<template>
    <div class="room-editor">
        <div class="room-editor__header">
            <NcButton variant="tertiary" @click="$emit('cancel')">
                <template #icon>
                    <ArrowLeft :size="20" />
                </template>
                {{ t('roomvox', 'Back') }}
            </NcButton>
            <h2>
                {{ creating
                    // TRANSLATORS Heading
                    ? t('roomvox', 'New room')
                    // TRANSLATORS Heading
                    : t('roomvox', 'Edit room') }}
            </h2>
        </div>

        <div class="room-editor__form">
            <div class="form-section">
                <!-- TRANSLATORS Section heading for general settings -->
                <h3>{{ t('roomvox', 'General') }}</h3>
                <div class="form-grid">
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-name">{{ t('roomvox', 'Room name') }}</label>
                        <NcTextField
                            id="room-name"
                            label-outside
                            v-model="form.name"
                            :placeholder="t('roomvox', 'e.g. Meeting Room 1')"
                            :error="!!errors.name"
                            :helper-text="errors.name"
                            required
                            @update:model-value="clearError('name')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-number">{{ t('roomvox', 'Room number') }}</label>
                        <NcTextField
                            id="room-number"
                            label-outside
                            v-model="form.roomNumber"
                            :placeholder="// TRANSLATORS Placeholder: example room number; keep the format, translate floor and room
                                t('roomvox', 'e.g. 2.17 (floor.room)')" />
                    </div>
                    <div class="form-field">
                        <label for="room-capacity">{{ t('roomvox', 'Capacity') }}</label>
                        <NcTextField
                            id="room-capacity"
                            label-outside
                            v-model="form.capacity"
                            :error="!!errors.capacity"
                            :helper-text="errors.capacity"
                            type="number"
                            :placeholder="// TRANSLATORS Placeholder of the capacity field
                                t('roomvox', 'Number of seats')"
                            @update:model-value="clearError('capacity')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label: the floor of the building -->
                        <label for="room-floor">{{ t('roomvox', 'Floor') }}</label>
                        <NcTextField
                            id="room-floor"
                            label-outside
                            v-model="form.floor"
                            :placeholder="t('roomvox', 'e.g. {example}', { example: '2' }, asText)" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-type">{{ t('roomvox', 'Room type') }}</label>
                        <NcSelect
                            input-id="room-type"
                            label-outside
                            :model-value="roomTypeOptions.find(o => o.id === form.roomType) || roomTypeOptions[0]"
                            :options="roomTypeOptions"
                            label="label"
                            :clearable="false"
                            @update:model-value="form.roomType = $event?.id || 'meeting-room'" />
                    </div>
                </div>

                <h4>{{ t('roomvox', 'Location') }}</h4>
                <div class="form-grid">
                    <div class="form-field">
                        <label for="room-building">{{ t('roomvox', 'Building') }}</label>
                        <NcTextField
                            id="room-building"
                            label-outside
                            v-model="form.building"
                            :placeholder="// TRANSLATORS Placeholder: example building name; may be replaced by a local example
                                t('roomvox', 'e.g. Building A')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-street">{{ t('roomvox', 'Street and number') }}</label>
                        <NcTextField
                            id="room-street"
                            label-outside
                            v-model="form.street"
                            :placeholder="// TRANSLATORS Placeholder: example street address; may be replaced by a local example
                                t('roomvox', 'e.g. Heidelberglaan 8')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-postal-code">{{ t('roomvox', 'Postal code') }}</label>
                        <NcTextField
                            id="room-postal-code"
                            label-outside
                            v-model="form.postalCode"
                            :placeholder="// TRANSLATORS Placeholder: example postal code; may be replaced by a local example
                                t('roomvox', 'e.g. 3584 CS')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-city">{{ t('roomvox', 'City') }}</label>
                        <NcTextField
                            id="room-city"
                            label-outside
                            v-model="form.city"
                            :placeholder="// TRANSLATORS Placeholder: example city; may be replaced by a local example
                                t('roomvox', 'e.g. Utrecht')" />
                    </div>
                </div>

                <div class="form-field">
                    <label for="room-description">{{ t('roomvox', 'Description') }}</label>
                    <NcTextArea
                        id="room-description"
                        label-outside
                        v-model="form.description"
                        :placeholder="// TRANSLATORS Placeholder
                            t('roomvox', 'Optional room description')"
                        resize="vertical" />
                </div>

                <div class="form-field">
                    <label for="room-contact">{{ t('roomvox', 'Responsible contact (visible to viewers)') }}</label>
                    <NcTextField
                        id="room-contact"
                        label-outside
                        v-model="form.responsibleContact"
                        :placeholder="// TRANSLATORS Placeholder of the responsible contact field; {email} is an example email address
                            t('roomvox', 'e.g. {email} or \'Ask building manager\'', { email: 'anne@voxcloud.nl' }, asText)"
                        maxlength="255" />
                </div>

                <!-- A bare <label> above a group of switches is announced for
                     none of them. fieldset/legend is the grouping semantic, so
                     a screen reader names "Facilities" at every switch. -->
                <fieldset class="form-field facilities-fieldset">
                    <legend>{{ t('roomvox', 'Facilities') }}</legend>
                    <div class="facilities-grid">
                        <NcCheckboxRadioSwitch
                            v-for="facility in availableFacilities"
                            :key="facility.id"
                            :model-value="form.facilities.includes(facility.id)"
                            @update:model-value="toggleFacility(facility.id, $event)">
                            {{ facility.label }}
                        </NcCheckboxRadioSwitch>
                    </div>
                </fieldset>

                <div class="form-field">
                    <NcCheckboxRadioSwitch :model-value="form.autoAccept" @update:model-value="form.autoAccept = $event">
                        {{ t('roomvox', 'Auto-accept bookings (no manual approval required)') }}
                    </NcCheckboxRadioSwitch>
                </div>

                <div v-if="!creating" class="form-field">
                    <NcCheckboxRadioSwitch :model-value="form.active" @update:model-value="form.active = $event">
                        {{ t('roomvox', 'Room is active and bookable') }}
                    </NcCheckboxRadioSwitch>
                </div>

                <div class="form-field">
                    <NcButton variant="tertiary" @click="showEmailField = !showEmailField">
                        {{ showEmailField
                            // TRANSLATORS Toggle button
                            ? t('roomvox', 'Hide email settings')
                            // TRANSLATORS Toggle button that shows the email address field
                            : t('roomvox', 'Custom email address') }}
                    </NcButton>
                    <div v-if="showEmailField" class="email-advanced">
                        <p class="section-description">
                            <!-- TRANSLATORS CalDAV is a calendar protocol; keep the name -->
                            {{ t('roomvox', 'A unique email is auto-generated for CalDAV scheduling. Only change this if you need a specific address.') }}
                        </p>
                        <!-- TRANSLATORS Field label -->
                        <label for="room-email">{{ t('roomvox', 'Email address') }}</label>
                        <NcTextField
                            id="room-email"
                            label-outside
                            v-model="form.email"
                            :placeholder="t('roomvox', 'Leave empty for auto-generated address')"
                            :error="!!errors.email"
                            :helper-text="errors.email"
                            type="email"
                            @update:model-value="clearError('email')" />
                    </div>
                </div>

                <div v-if="roomGroups.length > 0" class="form-field">
                    <!-- TRANSLATORS Field label -->
                    <label for="room-group">{{ t('roomvox', 'Room group') }}</label>
                    <NcSelect
                        input-id="room-group"
                        label-outside
                        :model-value="groupOptions.find(o => o.id === form.groupId) || groupOptions[0]"
                        :options="groupOptions"
                        label="label"
                        :clearable="false"
                        @update:model-value="form.groupId = $event?.id || null" />
                </div>
            </div>

            <div class="form-section">
                <!-- TRANSLATORS Section heading: when the room can be booked -->
                <h3>{{ t('roomvox', 'Availability') }}</h3>
                <p class="section-description">
                    {{ t('roomvox', 'Restrict when this room can be booked. Bookings outside these hours will be automatically declined.') }}
                </p>

                <div class="form-field">
                    <NcCheckboxRadioSwitch
                        :model-value="availability.enabled"
                        @update:model-value="availability.enabled = $event">
                        <!-- TRANSLATORS Switch label -->
                        {{ t('roomvox', 'Restrict booking hours') }}
                    </NcCheckboxRadioSwitch>
                </div>

                <div v-if="availability.enabled">
                    <div v-for="(rule, ruleIndex) in availability.rules"
                         :key="ruleIndex"
                         class="availability-rule">
                        <div class="rule-header">
                            <!-- TRANSLATORS Heading of an availability rule; {number} is its position, 1, 2, 3 -->
                            <span class="rule-label">{{ t('roomvox', 'Rule {number}', { number: ruleIndex + 1 }, asText) }}</span>
                            <NcButton v-if="availability.rules.length > 1"
                                      variant="tertiary"
                                      :aria-label="t('roomvox', 'Delete')"
                                      @click="removeRule(ruleIndex)">
                                <template #icon>
                                    <Close :size="20" />
                                </template>
                            </NcButton>
                        </div>

                        <fieldset class="form-field facilities-fieldset">
                            <!-- TRANSLATORS Field label: weekdays a rule applies to -->
                            <legend>{{ t('roomvox', 'Days') }}</legend>
                            <div class="days-grid">
                                <NcCheckboxRadioSwitch
                                    v-for="day in weekDays"
                                    :key="day.value"
                                    :model-value="rule.days.includes(day.value)"
                                    @update:model-value="toggleDay(ruleIndex, day.value, $event)">
                                    {{ day.label }}
                                </NcCheckboxRadioSwitch>
                            </div>
                        </fieldset>

                        <div class="time-grid">
                            <div class="form-field">
                                <NcDateTimePickerNative
                                    :model-value="timeToDate(rule.startTime)"
                                    type="time"
                                    :label="// TRANSLATORS Field label: start time of an availability rule
                                        t('roomvox', 'From')"
                                    @update:model-value="rule.startTime = dateToTime($event)" />
                            </div>
                            <div class="form-field">
                                <NcDateTimePickerNative
                                    :model-value="timeToDate(rule.endTime)"
                                    type="time"
                                    :label="// TRANSLATORS Field label: end time of an availability rule
                                        t('roomvox', 'To')"
                                    @update:model-value="rule.endTime = dateToTime($event)" />
                            </div>
                        </div>
                    </div>

                    <div class="availability-actions">
                        <NcButton variant="secondary" @click="addRule">
                            <!-- TRANSLATORS Button that adds an availability rule -->
                            {{ t('roomvox', '+ Add rule') }}
                        </NcButton>
                    </div>

                    <div class="availability-presets">
                        <!-- TRANSLATORS Label before buttons with ready-made availability rules -->
                        <span class="presets-label">{{ t('roomvox', 'Presets:') }}</span>
                        <NcButton variant="tertiary" @click="applyPreset([1,2,3,4,5], '08:00', '18:00')">
                            <!-- TRANSLATORS Preset button: Monday to Friday, 08:00 to 18:00 -->
                            {{ t('roomvox', 'Weekdays 08-18') }}
                        </NcButton>
                        <NcButton variant="tertiary" @click="applyPreset([1,2,3,4,5], '09:00', '17:00')">
                            <!-- TRANSLATORS Preset button: Monday to Friday, 09:00 to 17:00 -->
                            {{ t('roomvox', 'Weekdays 09-17') }}
                        </NcButton>
                    </div>
                </div>

                <div class="form-field horizon-field">
                    <!-- TRANSLATORS Field label: how many days ahead the room can be booked -->
                    <label for="room-horizon">{{ t('roomvox', 'Maximum booking horizon') }}</label>
                    <p class="section-description">
                        {{ t('roomvox', 'Limit how far in advance bookings can be made. Recurring events that extend beyond this limit will be declined. Set to 0 for no limit.') }}
                    </p>
                    <div class="horizon-input">
                        <NcTextField
                            id="room-horizon"
                            label-outside
                            v-model="form.maxBookingHorizon"
                            type="number"
                            :placeholder="t('roomvox', 'e.g. {example}', { example: '90' }, asText)"
                            min="0" />
                        <!-- TRANSLATORS Unit after the number field of the booking horizon -->
                        <span class="horizon-unit">{{ t('roomvox', 'days') }}</span>
                    </div>
                </div>
            </div>

            <div class="form-section">
                <!-- TRANSLATORS Section heading; SMTP is the protocol for sending mail -->
                <h3>{{ t('roomvox', 'SMTP configuration') }}</h3>
                <p class="section-description">
                    <!-- TRANSLATORS SMTP is the protocol for sending mail; keep the abbreviation -->
                    {{ t('roomvox', 'Optional: configure a dedicated SMTP server for this room. If empty, the global Nextcloud mail configuration is used.') }}
                </p>
                <div class="form-grid">
                    <div class="form-field">
                        <!-- TRANSLATORS Field label: the name of the mail server -->
                        <label for="room-smtp-host">{{ t('roomvox', 'SMTP host') }}</label>
                        <NcTextField
                            id="room-smtp-host"
                            label-outside
                            v-model="smtp.host"
                            :placeholder="t('roomvox', 'e.g. {example}', { example: 'smtp.company.com' }, asText)" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label: the port number of the mail server -->
                        <label for="room-smtp-port">{{ t('roomvox', 'SMTP port') }}</label>
                        <NcTextField
                            id="room-smtp-port"
                            label-outside
                            v-model="smtp.port"
                            :error="!!errors.smtpPort"
                            :helper-text="errors.smtpPort"
                            type="number"
                            placeholder="587"
                            @update:model-value="clearError('smtpPort')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label: login name for the mail server -->
                        <label for="room-smtp-username">{{ t('roomvox', 'Username') }}</label>
                        <NcTextField
                            id="room-smtp-username"
                            label-outside
                            v-model="smtp.username"
                            :placeholder="// TRANSLATORS Placeholder of the mail server login name field
                                t('roomvox', 'SMTP username')" />
                    </div>
                    <div class="form-field">
                        <!-- TRANSLATORS Field label -->
                        <label for="room-smtp-password">{{ t('roomvox', 'Password') }}</label>
                        <NcPasswordField
                            id="room-smtp-password"
                            label-outside
                            v-model="smtp.password"
                            :placeholder="creating ? '' : t('roomvox', 'Leave empty to keep current')" />
                    </div>
                </div>
                <fieldset class="form-field facilities-fieldset">
                    <!-- TRANSLATORS Field label: connection encryption, followed by the options None, TLS and SSL -->
                    <legend>{{ t('roomvox', 'Encryption') }}</legend>
                    <div class="encryption-options">
                        <NcCheckboxRadioSwitch
                            :model-value="smtp.encryption === 'tls'"
                            type="radio"
                            name="encryption"
                            @update:model-value="smtp.encryption = 'tls'">
                            TLS
                        </NcCheckboxRadioSwitch>
                        <NcCheckboxRadioSwitch
                            :model-value="smtp.encryption === 'ssl'"
                            type="radio"
                            name="encryption"
                            @update:model-value="smtp.encryption = 'ssl'">
                            SSL
                        </NcCheckboxRadioSwitch>
                        <NcCheckboxRadioSwitch
                            :model-value="smtp.encryption === 'none'"
                            type="radio"
                            name="encryption"
                            @update:model-value="smtp.encryption = 'none'">
                            <!-- TRANSLATORS Encryption option: no encryption -->
                            {{ t('roomvox', 'None') }}
                        </NcCheckboxRadioSwitch>
                    </div>
                </fieldset>
            </div>

            <div v-if="!creating" class="form-section">
                <!-- TRANSLATORS Section heading. A feed is a link that calendar apps subscribe to -->
                <h3>{{ t('roomvox', 'External calendar feed') }}</h3>
                <p class="section-description">
                    <!-- TRANSLATORS iCal is a calendar file format; keep the name. The app names are product names -->
                    {{ t('roomvox', 'Publish this room\'s bookings as an iCal feed that external calendar apps (Nextcloud Calendar, Outlook, Apple Calendar) and signage displays can subscribe to — no login required.') }}
                </p>

                <div class="form-field">
                    <NcCheckboxRadioSwitch
                        :model-value="feed.enabled"
                        :disabled="feed.busy"
                        @update:model-value="toggleFeed($event)">
                        <!-- TRANSLATORS Switch label -->
                        {{ t('roomvox', 'Enable external feed') }}
                    </NcCheckboxRadioSwitch>
                </div>

                <NcNoteCard v-if="feed.enabled" type="warning">
                    {{ t('roomvox', 'Anyone with this URL can see the titles and organizers of all bookings for this room. Only share it with people or systems you trust. If a URL leaks, regenerate it below.') }}
                </NcNoteCard>

                <div v-if="feed.enabled && feed.url" class="form-field">
                    <!-- TRANSLATORS Field label: the link to the calendar feed -->
                    <label for="room-feed-url">{{ t('roomvox', 'Feed URL') }}</label>
                    <div class="feed-url-row">
                        <NcTextField
                            id="room-feed-url"
                            label-outside
                            :model-value="feed.url"
                            :readonly="true" />
                        <NcButton variant="secondary" :disabled="feed.busy" @click="copyFeedUrl">
                            {{ feed.copied
                                // TRANSLATORS Button text after copying to the clipboard
                                ? t('roomvox', 'Copied')
                                // TRANSLATORS Button: copy to the clipboard (verb)
                                : t('roomvox', 'Copy') }}
                        </NcButton>
                    </div>
                    <NcButton variant="tertiary" :disabled="feed.busy" @click="regenerateFeed">
                        <template #icon>
                            <NcLoadingIcon v-if="feed.busy" :size="20" />
                        </template>
                        <!-- TRANSLATORS Button: create a new feed link, the old one stops working -->
                        {{ t('roomvox', 'Regenerate URL') }}
                    </NcButton>
                    <p class="section-description">
                        {{ t('roomvox', 'Regenerating creates a new URL and immediately breaks any existing subscriptions.') }}
                    </p>
                </div>

                <NcNoteCard v-if="feed.error" type="error">
                    {{ feed.error }}
                </NcNoteCard>
            </div>

            <div v-if="exchangeGlobalEnabled" class="form-section">
                <!-- TRANSLATORS Section heading; Exchange is Microsoft Exchange -->
                <h3>{{ t('roomvox', 'Exchange calendar sync') }}</h3>
                <p class="section-description">
                    <!-- TRANSLATORS Microsoft 365 Exchange is a product name -->
                    {{ t('roomvox', 'Map this room to a Microsoft 365 Exchange room resource. Bookings will be synced bidirectionally.') }}
                </p>

                <div class="form-grid">
                    <div class="form-field">
                        <!-- TRANSLATORS Field label: email address of the room mailbox in Microsoft Exchange -->
                        <label for="room-exchange-email">{{ t('roomvox', 'Exchange resource email') }}</label>
                        <NcTextField
                            id="room-exchange-email"
                            label-outside
                            v-model="exchange.resourceEmail"
                            :placeholder="t('roomvox', 'e.g. {example}', { example: 'conference-room@company.com' }, asText)"
                            type="email" />
                    </div>
                    <div class="form-field exchange-validate-field">
                        <span class="field-spacer" aria-hidden="true">&nbsp;</span>
                        <NcButton
                            variant="secondary"
                            :disabled="exchangeValidating || !exchange.resourceEmail"
                            @click="validateResource">
                            <template v-if="exchangeValidating" #icon>
                                <NcLoadingIcon :size="20" />
                            </template>
                            {{ exchangeValidating
                                // TRANSLATORS Button text while the address is checked
                                ? t('roomvox', 'Validating …')
                                // TRANSLATORS Button: check the address (verb)
                                : t('roomvox', 'Validate') }}
                        </NcButton>
                    </div>
                </div>

                <NcNoteCard v-if="exchangeValidateResult" :type="exchangeValidateResult.success ? 'success' : 'error'" class="exchange-note">
                    {{ exchangeValidateResult.message }}
                </NcNoteCard>

                <div class="form-field">
                    <NcCheckboxRadioSwitch
                        :model-value="exchange.syncEnabled"
                        @update:model-value="exchange.syncEnabled = $event">
                        {{ t('roomvox', 'Enable sync for this room') }}
                    </NcCheckboxRadioSwitch>
                </div>

                <div v-if="!creating && exchange.resourceEmail" class="exchange-status">
                    <div v-if="exchange.initialSyncStatus === 'pending' || exchange.initialSyncStatus === 'syncing'"
                         class="exchange-initial-sync">
                        <NcLoadingIcon :size="20" />
                        <span>{{ exchange.initialSyncStatus === 'pending'
                            // TRANSLATORS Status; Exchange is Microsoft Exchange
                            ? t('roomvox', 'Exchange sync queued …')
                            // TRANSLATORS Status; Exchange is Microsoft Exchange
                            : t('roomvox', 'Syncing Exchange calendar …') }}</span>
                    </div>

                    <div v-if="exchange.initialSyncStatus === 'failed'" class="exchange-initial-sync exchange-sync-failed">
                        <!-- TRANSLATORS Label followed by an error message -->
                        <span>{{ t('roomvox', 'Initial sync failed:') }} {{ exchange.initialSyncError }}</span>
                        <NcButton variant="secondary" @click="retryInitialSync">
                            <!-- TRANSLATORS Button -->
                            {{ t('roomvox', 'Retry') }}
                        </NcButton>
                    </div>

                    <NcNoteCard v-if="exchange.initialSyncStatus === 'completed'" type="success" class="exchange-note">
                        <!-- TRANSLATORS Status; Exchange is Microsoft Exchange -->
                        {{ t('roomvox', 'Exchange calendar synced successfully') }}
                    </NcNoteCard>

                    <div v-if="exchange.lastSyncAt" class="exchange-status-row">
                        <!-- TRANSLATORS Label followed by a date and time -->
                        <span class="exchange-status-label">{{ t('roomvox', 'Last synced:') }}</span>
                        <span>{{ new Date(exchange.lastSyncAt).toLocaleString(ncLocale) }}</span>
                    </div>
                    <div v-if="exchange.lastError" class="exchange-status-row exchange-status-error">
                        <!-- TRANSLATORS Label followed by an error message -->
                        <span class="exchange-status-label">{{ t('roomvox', 'Last error:') }}</span>
                        <span>{{ exchange.lastError }}</span>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <NcButton variant="primary" @click="save">
                    {{ creating
                        // TRANSLATORS Button
                        ? t('roomvox', 'Create room')
                        // TRANSLATORS Button
                        : t('roomvox', 'Save changes') }}
                </NcButton>
                <NcButton variant="secondary" @click="$emit('cancel')">
                    {{ t('roomvox', 'Cancel') }}
                </NcButton>
                <NcButton
                    v-if="!creating"
                    variant="secondary"
                    @click="$emit('manage-permissions', room)">
                    <!-- TRANSLATORS Button -->
                    {{ t('roomvox', 'Manage permissions') }}
                </NcButton>
                <NcButton
                    v-if="!creating"
                    variant="error"
                    @click="showDeleteDialog = true">
                    <!-- TRANSLATORS Button and dialog title -->
                    {{ t('roomvox', 'Delete room') }}
                </NcButton>
            </div>
        </div>

        <NcDialog
            v-if="showDeleteDialog"
            :name="t('roomvox', 'Delete room')"
            @closing="showDeleteDialog = false">
            <p>{{ t('roomvox', 'Are you sure you want to delete this room? This action cannot be undone.') }}</p>
            <template #actions>
                <NcButton variant="secondary" @click="showDeleteDialog = false">
                    {{ t('roomvox', 'Cancel') }}
                </NcButton>
                <NcButton variant="error" @click="showDeleteDialog = false; $emit('delete', room.id)">
                    <!-- TRANSLATORS Accessible name of a delete button (icon only); read by screen readers -->
                    {{ t('roomvox', 'Delete') }}
                </NcButton>
            </template>
        </NcDialog>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onBeforeUnmount } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import Close from 'vue-material-design-icons/Close.vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { getLanguage } from '@nextcloud/l10n'
import { t, asText } from '../l10n.js'
import { validateExchangeResource, retryInitialExchangeSync, getSettings, getRoom, manageRoomFeed } from '../services/api.js'

const ncLocale = getLanguage().replace('_', '-')

// Availability rules store times as "HH:MM"; NcDateTimePickerNative works with a Date.
const timeToDate = (hhmm) => {
    if (!hhmm) {
        return null
    }
    const [hours, minutes] = hhmm.split(':').map(Number)
    const date = new Date()
    date.setHours(hours, minutes, 0, 0)
    return date
}
const dateToTime = (date) => {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return ''
    }
    return String(date.getHours()).padStart(2, '0') + ':' + String(date.getMinutes()).padStart(2, '0')
}

const props = defineProps({
    room: { type: Object, default: null },
    creating: { type: Boolean, default: false },
    roomGroups: { type: Array, default: () => [] },
    roomTypes: { type: Array, default: () => [] },
    facilities: { type: Array, default: () => [] },
})

const emit = defineEmits(['save', 'cancel', 'delete', 'manage-permissions'])

const showDeleteDialog = ref(false)
const showEmailField = ref(false)

// Room types and facilities come from /api/settings, which translates the
// built-in defaults (RoomCatalogService, seeded in English); there is no second copy here.
const availableFacilities = computed(() => props.facilities)

const weekDays = computed(() => [
    { value: 1, label: t('roomvox', 'Mon') },
    { value: 2, label: t('roomvox', 'Tue') },
    { value: 3, label: t('roomvox', 'Wed') },
    { value: 4, label: t('roomvox', 'Thu') },
    { value: 5, label: t('roomvox', 'Fri') },
    { value: 6, label: t('roomvox', 'Sat') },
    { value: 0, label: t('roomvox', 'Sun') },
])

const groupOptions = computed(() => {
    return [
        // TRANSLATORS Option in the room group picker: the room belongs to no group
        { id: null, label: t('roomvox', 'No group') },
        ...props.roomGroups.map(g => ({ id: g.id, label: g.name })),
    ]
})

const roomTypeOptions = computed(() => props.roomTypes)

const form = reactive({
    name: '',
    email: '',
    description: '',
    responsibleContact: '',
    capacity: 0,
    roomNumber: '',
    floor: '',
    roomType: 'meeting-room',
    building: '',
    street: '',
    postalCode: '',
    city: '',
    facilities: [],
    autoAccept: false,
    active: true,
    groupId: null,
    maxBookingHorizon: 0,
})

const smtp = reactive({
    host: '',
    port: 587,
    username: '',
    password: '',
    encryption: 'tls',
})

const feed = reactive({
    enabled: false,
    url: null,
    busy: false,
    copied: false,
    error: '',
})

const availability = reactive({
    enabled: false,
    rules: [],
})

const errors = reactive({
    name: '',
    email: '',
    capacity: '',
    smtpPort: '',
})

// Exchange sync state
const exchangeGlobalEnabled = ref(false)
const exchange = reactive({
    resourceEmail: '',
    syncEnabled: false,
    lastSyncAt: null,
    lastError: null,
    initialSyncStatus: null,
    initialSyncError: null,
})
const exchangeValidating = ref(false)
const exchangeValidateResult = ref(null)
let syncPollInterval = null

const loadExchangeGlobalState = async () => {
    try {
        const response = await getSettings()
        exchangeGlobalEnabled.value = response.data.exchangeEnabled || false
    } catch {
        // ignore
    }
}
loadExchangeGlobalState()

const validateResource = async () => {
    exchangeValidating.value = true
    exchangeValidateResult.value = null
    try {
        const response = await validateExchangeResource(exchange.resourceEmail)
        // TRANSLATORS Result of checking an Exchange room address
        exchangeValidateResult.value = { success: true, message: response.data.displayName || t('roomvox', 'Resource found') }
    } catch (e) {
        // TRANSLATORS Result of checking an Exchange room address
        exchangeValidateResult.value = { success: false, message: e.response?.data?.error || t('roomvox', 'Resource not found') }
    } finally {
        exchangeValidating.value = false
    }
}

const retryInitialSync = async () => {
    if (!props.room?.id) return
    try {
        await retryInitialExchangeSync(props.room.id)
        exchange.initialSyncStatus = 'pending'
        exchange.initialSyncError = null
        startSyncPolling()
    } catch (e) {
        exchange.initialSyncError = e.response?.data?.error || t('roomvox', 'Failed to queue sync')
    }
}

const applyFeedResult = (data) => {
    feed.enabled = data.feedEnabled
    feed.url = data.feedUrl || null
}

const toggleFeed = async (enabled) => {
    if (!props.room?.id || feed.busy) return
    feed.busy = true
    feed.error = ''
    try {
        const res = await manageRoomFeed(props.room.id, enabled ? 'enable' : 'disable')
        applyFeedResult(res.data)
    } catch (e) {
        // TRANSLATORS Error; the feed is the room's calendar feed link
        feed.error = e.response?.data?.error || t('roomvox', 'Failed to update feed')
    } finally {
        feed.busy = false
    }
}

const regenerateFeed = async () => {
    if (!props.room?.id || feed.busy) return
    feed.busy = true
    feed.error = ''
    try {
        const res = await manageRoomFeed(props.room.id, 'rotate')
        applyFeedResult(res.data)
    } catch (e) {
        // TRANSLATORS Error; the feed is the room's calendar feed link
        feed.error = e.response?.data?.error || t('roomvox', 'Failed to regenerate feed')
    } finally {
        feed.busy = false
    }
}

const copyFeedUrl = async () => {
    if (!feed.url) return
    try {
        await navigator.clipboard.writeText(feed.url)
        feed.copied = true
        setTimeout(() => { feed.copied = false }, 2000)
    } catch {
        feed.error = t('roomvox', 'Could not copy to clipboard')
    }
}

const startSyncPolling = () => {
    if (syncPollInterval) return
    syncPollInterval = setInterval(async () => {
        try {
            const res = await getRoom(props.room.id)
            const config = res.data.exchangeConfig
            exchange.initialSyncStatus = config?.initialSyncStatus ?? null
            exchange.initialSyncError = config?.initialSyncError ?? null
            exchange.lastSyncAt = config?.lastSyncAt ?? null
            exchange.lastError = config?.lastError ?? null
            if (!['pending', 'syncing'].includes(exchange.initialSyncStatus)) {
                clearInterval(syncPollInterval)
                syncPollInterval = null
            }
        } catch {
            // ignore polling errors
        }
    }, 5000)
}

onBeforeUnmount(() => {
    if (syncPollInterval) {
        clearInterval(syncPollInterval)
        syncPollInterval = null
    }
})

const clearError = (field) => {
    errors[field] = ''
}

const validate = () => {
    let valid = true

    if (!form.name.trim()) {
        errors.name = t('roomvox', 'Room name is required')
        valid = false
    }

    if (form.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) {
        // TRANSLATORS Error under the email field
        errors.email = t('roomvox', 'Invalid email address')
        valid = false
    }

    if (form.capacity < 0) {
        errors.capacity = t('roomvox', 'Capacity cannot be negative')
        valid = false
    }

    const port = Number(smtp.port)
    if (smtp.host && (port < 1 || port > 65535)) {
        errors.smtpPort = t('roomvox', 'Port must be between 1 and 65535')
        valid = false
    }

    return valid
}

// Initialize form from room data
watch(() => props.room, (room) => {
    if (room) {
        // Parse address "Building, Street, PostalCode, City" into separate fields
        const addressParts = (room.address || '').split(',').map(s => s.trim())
        let building = '', street = '', postalCode = '', city = ''
        if (addressParts.length >= 4) {
            building = addressParts[0]
            street = addressParts[1]
            postalCode = addressParts[2]
            city = addressParts.slice(3).join(', ')
        } else if (addressParts.length === 3) {
            // Legacy: "Building, Street, City" — detect postal code in 3rd part
            const third = addressParts[2]
            if (/^\d{4}\s*[A-Z]{2}$/i.test(third.trim())) {
                // "Building, Street, PostalCode" (no city)
                building = addressParts[0]
                street = addressParts[1]
                postalCode = third
            } else {
                building = addressParts[0]
                street = addressParts[1]
                city = third
            }
        } else if (addressParts.length === 2) {
            building = addressParts[0]
            street = addressParts[1]
        } else if (addressParts.length === 1) {
            street = addressParts[0]
        }

        Object.assign(form, {
            name: room.name || '',
            email: room.email || '',
            description: room.description || '',
            responsibleContact: room.responsibleContact || '',
            capacity: room.capacity || 0,
            roomNumber: room.roomNumber || '',
            floor: room.floor || '',
            roomType: room.roomType || 'meeting-room',
            building,
            street,
            postalCode,
            city,
            facilities: room.facilities || [],
            autoAccept: room.autoAccept || false,
            active: room.active !== false,
            groupId: room.groupId || null,
            maxBookingHorizon: room.maxBookingHorizon || 0,
        })
        // Show email field if room has a custom (non-auto-generated) email
        showEmailField.value = room.email && !room.email.endsWith('@roomvox.local')
        // External feed state (feedUrl is only present when enabled; the raw
        // secret is never sent to the client). The room list omits feedUrl, so
        // fetch the full room to obtain it when the feed is already enabled.
        feed.enabled = !!room.feedEnabled
        feed.url = room.feedUrl || null
        feed.error = ''
        if (feed.enabled && !feed.url && room.id) {
            getRoom(room.id)
                .then(res => { feed.url = res.data.feedUrl || null })
                .catch(() => {})
        }
        if (room.smtpConfig) {
            Object.assign(smtp, {
                host: room.smtpConfig.host || '',
                port: room.smtpConfig.port || 587,
                username: room.smtpConfig.username || '',
                password: '',
                encryption: room.smtpConfig.encryption || 'tls',
            })
        }
        if (room.exchangeConfig) {
            Object.assign(exchange, {
                resourceEmail: room.exchangeConfig.resourceEmail || '',
                syncEnabled: room.exchangeConfig.syncEnabled || false,
                lastSyncAt: room.exchangeConfig.lastSyncAt || null,
                lastError: room.exchangeConfig.lastError || null,
                initialSyncStatus: room.exchangeConfig.initialSyncStatus || null,
                initialSyncError: room.exchangeConfig.initialSyncError || null,
            })
            // Start polling if initial sync is in progress
            if (['pending', 'syncing'].includes(exchange.initialSyncStatus)) {
                startSyncPolling()
            }
        }
        if (room.availabilityRules) {
            availability.enabled = room.availabilityRules.enabled || false
            availability.rules = (room.availabilityRules.rules || []).map(r => ({
                days: [...(r.days || [])],
                startTime: r.startTime || '08:00',
                endTime: r.endTime || '18:00',
            }))
        }
    }
}, { immediate: true })

const toggleFacility = (facilityId, checked) => {
    if (checked) {
        if (!form.facilities.includes(facilityId)) {
            form.facilities.push(facilityId)
        }
    } else {
        form.facilities = form.facilities.filter(f => f !== facilityId)
    }
}

const toggleDay = (ruleIndex, day, checked) => {
    const rule = availability.rules[ruleIndex]
    if (checked) {
        if (!rule.days.includes(day)) {
            rule.days.push(day)
        }
    } else {
        rule.days = rule.days.filter(d => d !== day)
    }
}

const addRule = () => {
    availability.rules.push({ days: [], startTime: '08:00', endTime: '18:00' })
}

const removeRule = (index) => {
    availability.rules.splice(index, 1)
}

const applyPreset = (days, startTime, endTime) => {
    availability.enabled = true
    availability.rules = [{ days: [...days], startTime, endTime }]
}

const save = () => {
    if (!validate()) return

    const data = { ...form }

    // Compose address as 4-part format "Building, Street, PostalCode, City".
    // Always emit all 4 positions (empty parts kept) so reload can map them
    // back positionally — filtering empties would shift fields (issue #6).
    const parts = [form.building, form.street, form.postalCode, form.city].map(s => s.trim())
    data.address = parts.some(p => p) ? parts.join(', ') : ''
    delete data.building
    delete data.street
    delete data.postalCode
    delete data.city

    // Include availability rules
    data.availabilityRules = {
        enabled: availability.enabled,
        rules: availability.rules.map(r => ({
            days: [...r.days],
            startTime: r.startTime,
            endTime: r.endTime,
        })),
    }

    // Only include SMTP config if something is filled in
    if (smtp.host) {
        data.smtpConfig = { ...smtp }
        // Don't send empty password on update (keep existing)
        if (!props.creating && !smtp.password) {
            delete data.smtpConfig.password
        }
    } else {
        data.smtpConfig = null
    }

    // Include Exchange config if resource email is set
    if (exchange.resourceEmail) {
        data.exchangeConfig = {
            resourceEmail: exchange.resourceEmail,
            syncEnabled: exchange.syncEnabled,
        }
    } else {
        data.exchangeConfig = null
    }

    emit('save', data)
}
</script>

<style scoped>
.room-editor__header {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 24px;
}

.room-editor__header h2 {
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

.form-section h4 {
    font-size: 15px;
    font-weight: 600;
    margin-bottom: 12px;
    color: var(--color-text-maxcontrast);
}

.section-description {
    color: var(--color-text-maxcontrast);
    margin-top: -8px;
    margin-bottom: 16px;
    font-size: 13px;
}

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
    margin-bottom: 16px;
}

.form-field {
    margin-bottom: 16px;
}

.form-grid .form-field {
    margin-bottom: 0;
}

.form-field label,
.form-field .field-spacer {
    display: block;
    font-weight: 500;
    margin-bottom: 4px;
    font-size: 14px;
}

/* A fieldset carries a browser border and padding of its own; strip them so the
   grouping is semantic only and the legend reads exactly like the labels above. */
.facilities-fieldset {
    border: none;
    padding: 0;
    margin-inline: 0;
    min-inline-size: 0;
}

.facilities-fieldset legend {
    padding: 0;
    font-weight: 500;
    margin-bottom: 4px;
    font-size: 14px;
}

.facilities-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 4px;
}

.email-advanced {
    margin-top: 8px;
    padding: 12px;
    background: var(--color-background-dark);
    border-radius: var(--border-radius-large);
}

.encryption-options {
    display: flex;
    gap: 16px;
}

.feed-url-row {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-bottom: 8px;
}

.feed-url-row :deep(.input-field) {
    flex: 1 1 auto;
}

.availability-rule {
    background: var(--color-background-dark);
    border-radius: var(--border-radius-large);
    padding: 16px;
    margin-bottom: 12px;
}

.rule-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
}

.rule-label {
    font-weight: 600;
    font-size: 14px;
}

.days-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}

.time-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
}

.availability-actions {
    margin-bottom: 12px;
}

.availability-presets {
    display: flex;
    align-items: center;
    gap: 4px;
}

.presets-label {
    font-size: 13px;
    color: var(--color-text-maxcontrast);
}

.horizon-field {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid var(--color-border);
}

.horizon-input {
    display: flex;
    align-items: center;
    gap: 8px;
    max-width: 200px;
}

.horizon-unit {
    font-size: 14px;
    color: var(--color-text-maxcontrast);
    white-space: nowrap;
}

.form-actions {
    display: flex;
    gap: 12px;
    margin-top: 4px;
}

@media (max-width: 768px) {
    .form-grid {
        grid-template-columns: 1fr;
    }

    .facilities-grid {
        grid-template-columns: 1fr 1fr;
    }
}

/* Exchange sync section */
.exchange-validate-field {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
}

.exchange-note {
    margin-bottom: 16px;
}

.exchange-status {
    margin-top: 12px;
    padding: 12px;
    background: var(--color-background-dark);
    border-radius: var(--border-radius-large);
}

.exchange-status-row {
    display: flex;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 13px;
}

.exchange-status-label {
    font-weight: 600;
    white-space: nowrap;
}

.exchange-status-error {
    color: var(--color-error);
}

.exchange-initial-sync {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
    font-size: 13px;
}

.exchange-sync-failed {
    color: var(--color-error);
    flex-wrap: wrap;
}

@media (max-width: 480px) {
    .facilities-grid {
        grid-template-columns: 1fr;
    }

    .form-actions {
        flex-direction: column;
    }
}
</style>
