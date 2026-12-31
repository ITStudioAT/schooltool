<template>
    <section class="licences-page" aria-labelledby="licences-heading">
        <div class="licences-header">
            <div class="licences-header__title-group">
                <h2 id="licences-heading" class="licences-heading">{{ schoolOnly ? 'Lizenzmodelle' : 'Lizenzen' }}</h2>
                <span class="licences-count">{{ totalLicencesCount }} {{ totalLicencesCount === 1 ? 'Lizenz' : 'Lizenzen' }}</span>
            </div>

            <v-btn
                id="licences-create-btn"
                class="licence-action-btn text-none"
                color="primary"
                variant="flat"
                rounded="lg"
                prepend-icon="mdi-plus"
                @click="createLicence($event.currentTarget)">
                {{ schoolOnly ? 'Neues Lizenzmodell' : 'Neue Lizenz' }}
            </v-btn>
        </div>

        <form class="licences-search" role="search" aria-label="Lizenzen suchen" @submit.prevent="searchLicences">
            <v-text-field
                v-model="search_string"
                class="licences-search__field"
                label="Lizenzen durchsuchen"
                placeholder="Nach Name oder Beschreibung suchen"
                clearable
                variant="outlined"
                density="compact"
                hide-details="auto"
                :rules="[maxLength(255)]"
                @click:clear="clearLicenceSearch" />
            <div class="licences-search__actions">
                <v-btn type="submit" color="primary" variant="tonal" rounded="lg" class="licence-action-btn" :disabled="is_searching">
                    Suchen
                </v-btn>
                <v-btn
                    type="button"
                    variant="text"
                    rounded="lg"
                    class="licence-action-btn"
                    :disabled="is_searching"
                    @click="clearLicenceSearch">
                    Leeren
                </v-btn>
            </div>
        </form>

        <div v-if="licences.length === 0" class="licences-sheet licences-empty">Keine Lizenzen gefunden.</div>

        <ul v-else class="licences-sheet licences-list" aria-label="Lizenzliste">
            <li v-for="{ item, visibleModuleRoles, userRoles, userAccessNote } in licenceRows" :key="item.id" class="licence-row">
                <div class="licence-row__identity">
                    <span class="licence-row__symbol" aria-hidden="true">
                        <v-icon icon="mdi-certificate-outline" size="18" />
                    </span>
                    <div class="licence-row__copy">
                        <h3 class="licence-row__title">{{ item.name }}</h3>
                        <p v-if="item.long_name" class="licence-row__description">{{ item.long_name }}</p>
                        <div class="licence-row__meta">
                            <span
                                v-if="overviewDateRangeLabel(item.start_day_month, item.end_day_month)"
                                class="licence-row__period">
                                {{ overviewDateRangeLabel(item.start_day_month, item.end_day_month) }}
                            </span>
                            <span v-if="overviewPriceLabel(item.price_per_year)" class="licence-row__period licence-row__price">
                                Kosten: {{ overviewPriceLabel(item.price_per_year) }}
                            </span>
                            <div v-if="licenceTypeLabel(item.licence_type)" class="licence-row__types">
                                <v-chip size="small" variant="tonal" color="primary" class="licence-type-chip">
                                    {{ licenceTypeLabel(item.licence_type) }}
                                </v-chip>
                            </div>
                            <div v-else-if="hasVisibleOverviewLicenceBadges(licenceModelFor(item))" class="licence-row__types">
                                <v-chip
                                    v-if="licenceModelFor(item).school_licence_enabled"
                                    size="small"
                                    variant="tonal"
                                    color="primary"
                                    class="licence-type-chip">
                                    Schullizenz
                                </v-chip>
                                <v-chip
                                    v-if="!schoolOnly && licenceModelFor(item).admin_licence_enabled"
                                    size="small"
                                    variant="tonal"
                                    color="primary"
                                    class="licence-type-chip">
                                    Admin
                                </v-chip>
                                <v-chip
                                    v-if="!schoolOnly && licenceModelFor(item).user_licence_enabled"
                                    size="small"
                                    variant="tonal"
                                    color="primary"
                                    class="licence-type-chip">
                                    User-Lizenz
                                </v-chip>
                            </div>
                            <span v-else>Kein Lizenztyp aktiv</span>
                            <span v-if="schoolOnly && item.schools_count !== undefined">
                                Vergaben: {{ item.schools_count }}
                            </span>
                        </div>
                        <p v-if="schoolOnly && visibleModuleRoles.length" class="licence-row__description">
                            <strong>{{
                                visibleModuleRoles.length === 1
                                    ? 'Rolle fürs Adminmenü:'
                                    : 'Rollen fürs Adminmenü (eine genügt):'
                            }}</strong>
                            <template v-for="(role, index) in visibleModuleRoles" :key="role">
                                {{ index ? ', ' : ' ' }}<span class="text-no-wrap">
                                    <v-icon class="me-1" color="success" size="14" icon="mdi-check" aria-hidden="true" />{{
                                        displayRoleName(role)
                                    }}
                                </span>
                            </template>
                        </p>
                        <p v-else-if="schoolOnly && item.module_admin_role_names === null" class="licence-row__description">
                            Kein Modul verknüpft
                        </p>
                        <p v-if="schoolOnly && (userRoles.length || userAccessNote)" class="licence-row__description">
                            <strong>Nutzerzugang:</strong>
                            <template v-for="(role, index) in userRoles" :key="role">
                                {{ index ? ', ' : ' ' }}<span class="text-no-wrap">
                                    <v-icon class="me-1" color="success" size="14" icon="mdi-check" aria-hidden="true" />{{
                                        displayRoleName(role)
                                    }}
                                </span>
                            </template>
                            <template v-if="userAccessNote">
                                {{ userRoles.length ? ' · ' : ' ' }}<v-icon
                                    v-if="userAccessNote === 'Kein eigener Nutzerbereich'"
                                    class="me-1"
                                    color="error"
                                    size="14"
                                    icon="mdi-lock"
                                    aria-hidden="true" />{{ userAccessNote }}
                            </template>
                        </p>
                    </div>
                </div>

                <div class="licence-row__actions">
                    <v-btn
                        v-if="schoolOnly && item.school_licence_assignable === true"
                        variant="tonal"
                        color="primary"
                        rounded="lg"
                        class="licence-action-btn"
                        aria-haspopup="dialog"
                        :aria-label="`Schule zuordnen: ${item.name}`"
                        @click="openSchoolAssignment(item, $event.currentTarget)">
                        Schule zuordnen
                    </v-btn>
                    <v-btn
                        v-if="schoolOnly && isSchoolLicence(item)"
                        variant="tonal"
                        color="primary"
                        rounded="lg"
                        class="licence-action-btn"
                        :disabled="item.has_school_assignments !== true"
                        aria-haspopup="dialog"
                        :aria-label="`Schulen für ${item.name} anzeigen`"
                        @click="showAssignedSchools(item, $event.currentTarget)">
                        Schulen anzeigen
                    </v-btn>
                    <v-btn
                        v-if="!schoolOnly"
                        variant="outlined"
                        color="primary"
                        rounded="lg"
                        class="licence-action-btn"
                        :aria-label="`Lizenzmodell für ${item.name} bearbeiten`"
                        @click="openLicenceModel(item.id, $event.currentTarget)">
                        Lizenzmodell
                    </v-btn>
                    <v-btn
                        variant="outlined"
                        color="primary"
                        rounded="lg"
                        class="licence-action-btn"
                        :aria-label="`Stammdaten von ${item.name} bearbeiten`"
                        @click="editLicence(item.id, $event.currentTarget)">
                        Stammdaten
                    </v-btn>
                    <v-btn
                        variant="text"
                        color="error"
                        rounded="lg"
                        class="licence-action-btn licence-delete-btn"
                        :disabled="item.is_in_use === true"
                        :aria-label="`Lizenz ${item.name} löschen`"
                        @click="deleteLicence(item.id, $event.currentTarget)">
                        Löschen
                    </v-btn>
                </div>
            </li>
        </ul>

        <div v-if="licenceStore && safeMeta.last_page > 1" class="licences-pagination">
            <Pagination :meta="safeMeta" :store="licenceStore" selected_field="selected_licences" />
        </div>

        <v-dialog
            v-model="schoolAssignmentOpen"
            :persistent="schoolAssignmentSaving"
            max-width="520"
            aria-labelledby="licence-school-assignment-title"
            @after-leave="restoreDialogFocus">
            <v-card class="licence-dialog-card">
                <div class="licence-dialog-head">
                    <div class="licence-dialog-head__text">
                        <h3 id="licence-school-assignment-title" class="licence-dialog-title">Schule zuordnen</h3>
                        <p class="licence-dialog-subtitle text-break">{{ schoolAssignmentLicence?.name }}</p>
                    </div>
                </div>
                <form @submit.prevent="saveSchoolAssignment">
                    <v-card-text class="licence-dialog-body">
                        <p v-if="schoolAssignmentError" role="alert" class="text-error mb-3">{{ schoolAssignmentError }}</p>
                        <p v-if="schoolAssignmentLoading" role="status">Schulen werden geladen …</p>
                        <template v-else-if="schoolAssignmentLoadError">
                            <p role="alert">Die Schulen konnten nicht geladen werden.</p>
                            <v-btn variant="text" color="primary" class="licence-action-btn text-none" @click="loadSchoolAssignmentOptions">
                                Erneut versuchen
                            </v-btn>
                        </template>
                        <p v-else-if="!schoolAssignmentOptions.length">Es sind keine weiteren Schulen für diese Lizenz verfügbar.</p>
                        <template v-else>
                            <v-autocomplete
                                v-model="schoolAssignmentSchoolId"
                                :items="schoolAssignmentOptions"
                                label="Schule"
                                autofocus
                                :disabled="schoolAssignmentSaving" />
                            <SchoolLicenceValidityPicker
                                v-model="schoolAssignmentValidUntil"
                                v-model:date-open="schoolAssignmentDateOpen"
                                :disabled="schoolAssignmentSaving"
                                :error-messages="schoolAssignmentDateErrors" />
                        </template>
                    </v-card-text>
                    <div class="licence-dialog-footer">
                        <v-btn
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="schoolAssignmentSaving"
                            @click="schoolAssignmentOpen = false">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            type="submit"
                            variant="flat"
                            color="primary"
                            rounded="lg"
                            class="licence-action-btn"
                            :loading="schoolAssignmentSaving"
                            :disabled="!canSaveSchoolAssignment">
                            Schule zuordnen
                        </v-btn>
                    </div>
                </form>
            </v-card>
        </v-dialog>

        <v-dialog
            v-model="schoolsDialogOpen"
            max-width="680"
            :persistent="schoolsRevokeBusy"
            scrollable
            aria-labelledby="licence-schools-dialog-title"
            @after-leave="restoreDialogFocus">
            <v-card class="licence-dialog-card">
                <div class="licence-dialog-head">
                    <div class="licence-dialog-head__text">
                        <h3 id="licence-schools-dialog-title" class="licence-dialog-title">Zugeordnete Schulen</h3>
                        <p class="licence-dialog-subtitle text-break">{{ schoolsDialogLicenceName }}</p>
                    </div>
                    <v-btn
                        icon="mdi-close"
                        variant="text"
                        rounded="lg"
                        class="licence-dialog-close"
                        aria-label="Dialog schließen"
                        :disabled="schoolsRevokeBusy"
                        @click="closeSchoolsDialog" />
                </div>

                <template v-if="schoolsDialogStep === 'confirm'">
                    <v-card-text class="licence-dialog-body licence-revoke-review">
                        <p class="licence-revoke-copy">
                            Schullizenz <strong>{{ schoolsDialogLicenceName }}</strong> für folgende Schulen entziehen:
                        </p>
                        <ul class="licence-revoke-targets">
                            <li v-for="school in confirmedRevokeSchools" :key="school.school_licence_id">
                                {{ school.long_name }}
                            </li>
                        </ul>
                        <p class="licence-form-note">Der Entzug kann nicht rückgängig gemacht werden.</p>
                    </v-card-text>
                    <div class="licence-dialog-footer">
                        <v-btn
                            type="button"
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="schoolsRevokeBusy"
                            @click="cancelSchoolRevokeReview">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            type="button"
                            color="error"
                            variant="flat"
                            rounded="lg"
                            class="licence-action-btn"
                            :loading="schoolsRevokeBusy"
                            :disabled="schoolsRevokeBusy || confirmedRevokeSchools.length === 0"
                            @click="confirmSchoolRevoke">
                            Entzug bestätigen
                        </v-btn>
                    </div>
                </template>

                <template v-else>
                    <v-card-text class="licence-dialog-body licence-schools-body">
                        <p v-if="schoolsLoadError" role="alert">Die Schulen konnten nicht geladen werden.</p>
                        <p v-else-if="assignedSchools === null" role="status">Schulen werden geladen …</p>
                        <template v-else>
                            <div v-if="schoolsRevokeResult || schoolRevokeFailures.length" class="licence-revoke-result">
                                <p v-if="schoolsRevokeResult" role="status" aria-live="polite">{{ schoolsRevokeResult }}</p>
                                <ul v-if="schoolRevokeFailures.length" class="licence-revoke-failures">
                                    <li v-for="failure in schoolRevokeFailures" :key="failure.school_licence_id">
                                        {{ failure.name }}: {{ failure.message }}
                                    </li>
                                </ul>
                            </div>
                            <template v-if="assignedSchools.length">
                                <div class="licence-schools-toolbar">
                                    <v-checkbox
                                        :model-value="allSelectableSchoolsSelected"
                                        :indeterminate="isSchoolSelectionIndeterminate"
                                        :label="allSelectableSchoolsSelected ? 'Alle abwählen' : 'Alle auswählen'"
                                        :disabled="schoolsRevokeBusy || selectableSchools.length === 0"
                                        density="compact"
                                        hide-details
                                        color="primary"
                                        class="licence-schools-select-all"
                                        @update:model-value="toggleAllSelectableSchools" />
                                    <span class="licence-schools-count" aria-live="polite">
                                        {{ selectedSchools.length }} ausgewählt
                                    </span>
                                </div>
                                <ul class="licence-schools-scanlist" aria-label="Liste der zugeordneten Schulen">
                                    <li
                                        v-for="(school, index) in assignedSchools"
                                        :key="schoolRowKey(school, index)"
                                        class="licence-school-scanrow"
                                        :class="{ 'licence-school-scanrow--selected': isSchoolLicenceSelected(school) }">
                                        <v-checkbox
                                            :model-value="isSchoolLicenceSelected(school)"
                                            :disabled="!isSchoolSelectable(school) || schoolsRevokeBusy"
                                            :aria-label="`${school.long_name} auswählen`"
                                            density="compact"
                                            hide-details
                                            color="primary"
                                            class="licence-school-checkbox"
                                            @update:model-value="toggleSchoolLicenceSelection(school, $event)" />
                                        <div class="licence-school-identity">
                                            <span class="licence-school-name">{{ school.long_name }}</span>
                                            <span v-if="!isSchoolSelectable(school)" class="licence-school-lock-hint">
                                                {{ schoolLockHint(school) }}
                                            </span>
                                            <span v-if="schoolRevokeErrorFor(school)" class="licence-school-error">
                                                {{ schoolRevokeErrorFor(school) }}
                                            </span>
                                        </div>
                                        <span class="licence-school-status">{{ schoolStatusLabel(school) }}</span>
                                    </li>
                                </ul>
                            </template>
                            <p v-else>Dieser Lizenz ist keine Schule zugeordnet.</p>
                        </template>
                    </v-card-text>
                    <div class="licence-dialog-footer">
                        <v-btn
                            type="button"
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="schoolsRevokeBusy"
                            @click="closeSchoolsDialog">
                            Schließen
                        </v-btn>
                        <v-btn
                            type="button"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="schoolsRevokeBusy || selectedSchools.length === 0"
                            @click="startSchoolRevokeReview">
                            Lizenz entziehen …
                        </v-btn>
                    </div>
                </template>
            </v-card>
        </v-dialog>

        <v-dialog
            v-model="licenceDialogOpen"
            persistent
            :max-width="licenceDialogMaxWidth"
            scrollable
            aria-labelledby="licence-form-dialog-title"
            @after-leave="restoreDialogFocus">
            <v-card class="licence-dialog-card">
                <div class="licence-dialog-head">
                    <div class="licence-dialog-head__text">
                        <h3 id="licence-form-dialog-title" class="licence-dialog-title">{{ licenceDialogTitle }}</h3>
                        <p class="licence-dialog-subtitle">Stammdaten und Lizenzzeitraum</p>
                    </div>
                    <v-btn
                        icon="mdi-close"
                        variant="text"
                        rounded="lg"
                        class="licence-dialog-close"
                        aria-label="Dialog schließen"
                        :disabled="is_uploading"
                        @click="abort" />
                </div>

                <v-form ref="form" v-model="is_valid" class="licence-dialog-form" @submit.prevent="saveLicence(data)">
                    <v-card-text class="licence-dialog-body">
                        <div class="licence-form-group">
                            <h4 class="licence-form-group__title">Bezeichnung</h4>
                            <v-text-field
                                v-model="data.name"
                                label="Lizenz Bezeichnung"
                                variant="outlined"
                                :rules="[required(), maxLength(255)]" />
                            <v-text-field
                                v-model="data.long_name"
                                label="Kurze Beschreibung"
                                variant="outlined"
                                :rules="[maxLength(255)]" />
                            <template v-if="schoolOnly">
                                <v-text-field
                                    v-if="isLicenceTypeLocked"
                                    :model-value="lockedLicenceTypeLabel"
                                    label="Lizenztyp"
                                    variant="outlined"
                                    readonly
                                    hide-details
                                    class="mt-2" />
                                <v-select
                                    v-else
                                    v-model="licenceTypeSelection"
                                    label="Lizenztyp"
                                    :items="licenceTypeOptions"
                                    item-title="title"
                                    item-value="value"
                                    variant="outlined"
                                    clearable
                                    hide-details="auto"
                                    class="licence-type-select mt-2" />
                                <p v-if="licenceTypeHint" class="licence-form-note licence-type-hint">{{ licenceTypeHint }}</p>
                            </template>
                        </div>

                        <div class="licence-form-group">
                            <h4 class="licence-form-group__title">Tarif und Zeitraum</h4>
                            <v-text-field
                                v-model="data.price_per_year"
                                label="Kosten pro Jahr"
                                inputmode="numeric"
                                variant="outlined"
                                :rules="[positiveIntegerOrNull(), maxLength(255)]" />
                            <v-row dense>
                                <v-col cols="12" sm="6">
                                    <v-text-field
                                        v-model="data.start_day_month"
                                        label="Start-Datum"
                                        placeholder="TT.MM."
                                        maxlength="6"
                                        variant="outlined"
                                        :rules="[required(), validDayMonth()]"
                                        @blur="normalizeLicenceDayMonthField('start_day_month')" />
                                </v-col>
                            </v-row>
                            <p class="licence-form-note">End-Datum wird automatisch auf den Vortag gesetzt.</p>
                        </div>
                    </v-card-text>

                    <div class="licence-dialog-footer">
                        <v-btn
                            type="button"
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="is_uploading"
                            @click="abort">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            type="submit"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            class="licence-action-btn"
                            :loading="is_uploading"
                            :disabled="is_uploading">
                            Speichern
                        </v-btn>
                    </div>
                </v-form>
            </v-card>
        </v-dialog>

        <v-dialog
            v-model="licenceDeleteDialogOpen"
            persistent
            max-width="520"
            scrollable
            aria-labelledby="licence-delete-dialog-title"
            @after-leave="restoreDialogFocus">
            <v-card class="licence-dialog-card">
                <div class="licence-dialog-head">
                    <div class="licence-dialog-head__text">
                        <h3 id="licence-delete-dialog-title" class="licence-dialog-title">Lizenz löschen</h3>
                    </div>
                    <v-btn
                        icon="mdi-close"
                        variant="text"
                        rounded="lg"
                        class="licence-dialog-close"
                        aria-label="Dialog schließen"
                        :disabled="is_uploading"
                        @click="abort" />
                </div>

                <v-form class="licence-dialog-form" @submit.prevent="doDeleteLicences(selected_licences)">
                    <v-card-text class="licence-dialog-body">
                        <p class="licence-delete-copy">
                            Möchten Sie die Lizenz <strong>{{ selectedLicence ? selectedLicence.name : 'ohne Namen' }}</strong> wirklich löschen?
                        </p>
                        <p class="licence-form-note">Diese Aktion entfernt die ausgewählte Lizenz und kann nicht rückgängig gemacht werden.</p>
                    </v-card-text>

                    <div class="licence-dialog-footer">
                        <v-btn
                            type="button"
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="is_uploading"
                            @click="abort">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            type="submit"
                            color="error"
                            variant="flat"
                            rounded="lg"
                            class="licence-action-btn"
                            prepend-icon="mdi-delete"
                            :loading="is_uploading"
                            :disabled="is_uploading || !selectedLicenceId || selectedLicence?.is_in_use === true">
                            Löschen
                        </v-btn>
                    </div>
                </v-form>
            </v-card>
        </v-dialog>

        <v-dialog
            v-if="!schoolOnly"
            v-model="licenceModelDialogOpen"
            persistent
            :max-width="licenceModelDialogMaxWidth"
            scrollable
            aria-labelledby="licence-model-dialog-title"
            @after-leave="restoreDialogFocus">
            <v-card class="licence-dialog-card">
                <div class="licence-dialog-head">
                    <div class="licence-dialog-head__text">
                        <h3 id="licence-model-dialog-title" class="licence-dialog-title">Lizenzmodell</h3>
                        <p class="licence-dialog-subtitle">{{ selectedLicence ? selectedLicence.name : '' }}</p>
                    </div>
                    <v-btn
                        icon="mdi-close"
                        variant="text"
                        rounded="lg"
                        class="licence-dialog-close"
                        aria-label="Dialog schließen"
                        :disabled="is_saving_licence_model"
                        @click="closeLicenceModel" />
                </div>

                <v-form ref="licenceModelForm" v-model="is_licence_model_valid" class="licence-dialog-form" @submit.prevent="saveCurrentLicenceModel">
                    <v-card-text class="licence-dialog-body">
                        <div v-if="currentLicenceModel" class="licence-model-list">
                            <section
                                v-for="tier in licenceModelTiers"
                                :key="`licence-model-tier-${tier.key}`"
                                :data-tier="tier.key"
                                class="licence-model-tier">
                                <div class="licence-model-tier__head">
                                    <v-switch
                                        :model-value="currentLicenceModel[`${tier.key}_licence_enabled`]"
                                        :label="tier.label"
                                        color="primary"
                                        density="comfortable"
                                        hide-details
                                        class="licence-model-switch"
                                        @update:model-value="setTierEnabled(tier.key, $event)" />
                                    <p class="licence-model-tier__hint">{{ tier.description }}</p>
                                </div>

                                <div v-if="currentLicenceModel[`${tier.key}_licence_enabled`]" class="licence-model-tier__body">
                                    <v-text-field
                                        v-model="currentLicenceModel[`${tier.key}_price_per_year`]"
                                        :label="tier.priceLabel"
                                        inputmode="numeric"
                                        variant="outlined"
                                        :rules="[positiveIntegerOrNull(), maxLength(255)]" />

                                    <template v-if="tier.key !== 'school'">
                                        <div class="licence-role-group">
                                            <v-autocomplete
                                                :model-value="tier.key === 'admin' ? currentLicenceModel.admin_role_names : userRoleModelValue"
                                                :items="tier.key === 'admin' ? roleSelectionItems : userRoleSelectionItems"
                                                item-title="title"
                                                item-value="value"
                                                label="Wer braucht diese Lizenz?"
                                                multiple
                                                chips
                                                closable-chips
                                                variant="outlined"
                                                :error="tier.key === 'admin' ? missingAdminRoles : missingUserRoles"
                                                @update:model-value="tier.key === 'admin' ? onAdminRolesSelected($event) : onUserRolesSelected($event)" />

                                            <div v-if="tier.key === 'user'" class="licence-role-actions">
                                                <v-btn
                                                    type="button"
                                                    color="primary"
                                                    variant="tonal"
                                                    rounded="lg"
                                                    class="licence-action-btn"
                                                    @click="selectAllUserRoles">
                                                    Alle Rollen
                                                </v-btn>
                                            </div>

                                            <p
                                                v-if="tier.key === 'admin' ? missingAdminRoles : missingUserRoles"
                                                class="licence-inline-error"
                                                role="alert">
                                                Bitte mindestens eine Rolle auswählen oder diese Lizenzstufe ausschalten.
                                            </p>
                                        </div>
                                    </template>

                                    <div class="licence-storage-group">
                                        <v-checkbox
                                            :model-value="currentLicenceModel[`${tier.key}_storage_enabled`]"
                                            color="primary"
                                            density="comfortable"
                                            hide-details
                                            label="Speicherstaffel verwenden"
                                            @update:model-value="setStorageEnabled(tier.key, $event)" />

                                        <v-row v-if="currentLicenceModel[`${tier.key}_storage_enabled`]" dense class="mt-2">
                                            <v-col cols="12" sm="4">
                                                <v-text-field
                                                    v-model="currentLicenceModel[`${tier.key}_included_storage_gb`]"
                                                    label="Inkl. Speicher (GB)"
                                                    inputmode="numeric"
                                                    variant="outlined"
                                                    :rules="[positiveIntegerOrNull(), maxLength(255)]" />
                                            </v-col>
                                            <v-col cols="12" sm="4">
                                                <v-text-field
                                                    v-model="currentLicenceModel[`${tier.key}_extra_storage_step_gb`]"
                                                    label="Je weitere (GB)"
                                                    inputmode="numeric"
                                                    variant="outlined"
                                                    :rules="[positiveIntegerOrNull(), maxLength(255)]" />
                                            </v-col>
                                            <v-col cols="12" sm="4">
                                                <v-text-field
                                                    v-model="currentLicenceModel[`${tier.key}_extra_storage_step_price`]"
                                                    :label="tier.extraPriceLabel"
                                                    inputmode="numeric"
                                                    variant="outlined"
                                                    :rules="[positiveIntegerOrNull(), maxLength(255)]" />
                                            </v-col>
                                        </v-row>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </v-card-text>

                    <div class="licence-dialog-footer">
                        <v-btn
                            type="button"
                            variant="text"
                            rounded="lg"
                            class="licence-action-btn"
                            :disabled="is_saving_licence_model"
                            @click="closeLicenceModel">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            type="submit"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            class="licence-action-btn"
                            :loading="is_saving_licence_model"
                            :disabled="is_saving_licence_model">
                            Speichern
                        </v-btn>
                    </div>
                </v-form>
            </v-card>
        </v-dialog>
    </section>
</template>

<script>
import { applicationDate } from '@/helpers/date'
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import Pagination from '@/pages/components/Pagination.vue'
import SchoolLicenceValidityPicker from '@/pages/admin/settings/components/SchoolLicenceValidityPicker.vue'

// SPECIFIC

import { useLicenceStore } from '@/stores/admin/LicenceStore'
import { useRoleStore } from '@/stores/admin/RoleStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { show as showLicence } from '@/actions/App/Http/Controllers/Admin/LicenceController'
import {
    addLicence as addSchoolLicence,
    deleteLicence as deleteSchoolLicence,
    index as schoolsIndex,
} from '@/actions/App/Http/Controllers/Admin/SchoolController'

export default {
    setup() {
        return useValidationRulesSetup()
    },

    components: { Pagination, SchoolLicenceValidityPicker },

    props: {
        schoolOnly: Boolean,
    },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.licenceStore = useLicenceStore()
        this.roleStore = useRoleStore()
        await this.licenceStore.index()
    },

    beforeUnmount() {
        this.schoolsRequest?.abort()
        this.schoolAssignmentRequest?.abort()
    },

    data() {
        return {
            adminStore: null,
            licenceStore: null,
            roleStore: null,
            is_valid: false,
            is_uploading: false,
            is_searching: false,
            upload_file: null,
            licence_models: {},
            is_licence_model_valid: false,
            is_saving_licence_model: false,
            dialogTriggerElement: null,
            schoolsDialogOpen: false,
            schoolsDialogLicenceName: '',
            assignedSchools: null,
            schoolsLoadError: false,
            schoolsRequest: null,
            schoolsDialogStep: 'list',
            selectedSchoolLicenceIds: [],
            confirmedRevokeSchools: [],
            schoolsRevokeBusy: false,
            schoolsRevokeResult: '',
            schoolRevokeFailures: [],
            schoolAssignmentOpen: false,
            schoolAssignmentLicence: null,
            schoolAssignmentRequest: null,
            schoolAssignmentOptions: [],
            schoolAssignmentSchoolId: null,
            schoolAssignmentValidUntil: null,
            schoolAssignmentDateOpen: false,
            schoolAssignmentLoading: false,
            schoolAssignmentLoadError: false,
            schoolAssignmentSaving: false,
            schoolAssignmentError: '',
            schoolAssignmentDateErrors: [],
        }
    },

    watch: {
        schoolAssignmentOpen(open) {
            if (!open) this.schoolAssignmentRequest?.abort()
        },
        schoolsDialogOpen(open) {
            if (!open) {
                if (this.schoolsRevokeBusy) {
                    this.schoolsDialogOpen = true
                    return
                }
                this.schoolsRequest?.abort()
                this.resetSchoolRevokeSelection()
            }
        },
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action', 'config']),
        ...mapWritableState(useLicenceStore, ['licences', 'meta', 'selected_licences', 'search_string', 'data']),
        canSaveSchoolAssignment() {
            return !this.schoolAssignmentLoading && !this.schoolAssignmentLoadError && !this.schoolAssignmentSaving
                && (!this.schoolAssignmentDateOpen || Boolean(this.schoolAssignmentValidUntil))
                && this.schoolAssignmentOptions.some((school) => school.value === this.schoolAssignmentSchoolId)
        },
        licenceDialogOpen: {
            get() {
                return ['create_licence', 'edit_licence'].includes(this.action)
            },
            set(value) {
                if (!value) this.action = ''
            },
        },
        licenceDialogMaxWidth() {
            return 760
        },
        licenceDialogTitle() {
            if (this.action == 'create_licence') return 'Neue Lizenz'
            if (this.action == 'edit_licence') return 'Lizenz ändern'
            return 'Lizenz'
        },
        licenceDeleteDialogOpen: {
            get() {
                return this.action === 'delete_licence'
            },
            set(value) {
                if (!value) this.action = ''
            },
        },
        licenceModelDialogOpen: {
            get() {
                return this.action === 'licence_model'
            },
            set(value) {
                if (!value) this.action = ''
            },
        },
        licenceModelDialogMaxWidth() {
            return 1100
        },
        licenceRows() {
            return this.licences.map((item) => ({
                item,
                visibleModuleRoles: this.sortedRoleNames(
                    (item.module_admin_role_names ?? []).filter((role) => role !== 'admin' && role !== 'super_admin'),
                ),
                userRoles: this.sortedRoleNames(item.module_user_access?.role_names),
                userAccessNote: item.module_user_access?.note,
            }))
        },
        totalLicencesCount() {
            const total = Number(this.meta?.total)
            return Number.isFinite(total) && total >= 0 ? total : this.licences.length
        },
        safeMeta() {
            return {
                from: this.meta?.from ?? 0,
                to: this.meta?.to ?? 0,
                total: this.meta?.total ?? this.licences.length,
                current_page: this.meta?.current_page ?? 1,
                last_page: this.meta?.last_page ?? 1,
            }
        },
        selectedLicenceId() {
            return this.selected_licences[0] ?? null
        },
        selectedLicence() {
            return this.licences.find((item) => item.id === this.selectedLicenceId) || null
        },
        licenceTypeOptions() {
            return [
                { title: 'Schullizenz', value: 'school' },
                { title: 'User-Lizenz', value: 'user' },
            ]
        },
        isLicenceTypeLocked() {
            return this.data?.licence_type_locked === true
        },
        licenceTypeSelection: {
            get() {
                return this.data.licence_type === undefined ? this.legacyLicenceType : this.data.licence_type
            },
            set(value) {
                this.data.licence_type = value
            },
        },
        legacyLicenceType() {
            const model = this.data.licence_model
            if (model?.school_licence_enabled === true && !model.admin_licence_enabled && !model.user_licence_enabled) {
                return 'school'
            }
            return null
        },
        lockedLicenceTypeLabel() {
            return this.licenceTypeLabel(this.data.licence_type ?? this.data.licence_type_display ?? this.legacyLicenceType)
                || 'Nicht festgelegt (Altbestand)'
        },
        licenceTypeHint() {
            if (!this.schoolOnly) return ''

            const hints = []
            if (this.isLicenceTypeLocked) {
                hints.push('Der Lizenztyp kann nur vor einer Vergabe geändert werden. Stammdaten bleiben speicherbar.')
            }
            if (this.data?.licence_type === 'user') {
                hints.push('User-Rollen werden separat unter User-Lizenzen konfiguriert.')
            }
            return hints.join(' ')
        },
        currentLicenceModel() {
            const licenceId = this.selectedLicenceId
            if (!licenceId) return null

            if (!this.licence_models[licenceId]) {
                this.licence_models[licenceId] = this.normalizeLicenceModel(this.selectedLicence?.licence_model || null)
            }

            return this.licence_models[licenceId]
        },
        availableRoles() {
            return this.roleStore?.roles ?? []
        },
        selectableSchools() {
            return (Array.isArray(this.assignedSchools) ? this.assignedSchools : []).filter((school) =>
                this.isSchoolSelectable(school)
            )
        },
        selectedSchools() {
            return this.selectableSchools.filter((school) =>
                this.selectedSchoolLicenceIds.includes(this.schoolLicenceId(school))
            )
        },
        allSelectableSchoolsSelected() {
            return this.selectableSchools.length > 0 && this.selectedSchools.length === this.selectableSchools.length
        },
        isSchoolSelectionIndeterminate() {
            return this.selectedSchools.length > 0 && !this.allSelectableSchoolsSelected
        },
        licenceModelTiers() {
            const tiers = [
                {
                    key: 'school',
                    label: 'Schullizenz',
                    description: 'Deckt die Schule ab.',
                    priceLabel: 'Basis-Tarif pro Jahr',
                    extraPriceLabel: 'Mehrpreis pro Jahr',
                },
                {
                    key: 'admin',
                    label: 'Admin-Lizenz',
                    description: 'Persönliche Lizenz für ausgewählte Verwaltungsrollen.',
                    priceLabel: 'Basis-Tarif pro Monat',
                    extraPriceLabel: 'Mehrpreis pro Monat',
                },
                {
                    key: 'user',
                    label: 'User-Lizenz',
                    description: 'Persönliche Lizenz für ausgewählte Nutzerrollen.',
                    priceLabel: 'Basis-Tarif pro Monat',
                    extraPriceLabel: 'Mehrpreis pro Monat',
                },
            ]
            return this.schoolOnly ? tiers.filter((tier) => tier.key === 'school') : tiers
        },
        roleSelectionItems() {
            const names = []
            const pushName = (value) => {
                const name = typeof value === 'string' ? value.trim() : ''
                if (name && name !== '*' && !names.includes(name)) names.push(name)
            }

            for (const role of this.availableRoles) {
                pushName(role?.name)
            }
            for (const name of this.currentLicenceModel?.admin_role_names ?? []) {
                pushName(name)
            }
            for (const name of this.currentLicenceModel?.user_role_names ?? []) {
                pushName(name)
            }

            return names.map((name) => ({ title: name, value: name }))
        },
        userRoleSelectionItems() {
            return [{ title: 'Alle Rollen', value: '*' }, ...this.roleSelectionItems]
        },
        userRoleModelValue() {
            return Array.isArray(this.currentLicenceModel?.user_role_names) ? this.currentLicenceModel.user_role_names : []
        },
        missingAdminRoles() {
            const model = this.currentLicenceModel
            if (!model || !model.admin_licence_enabled) return false
            return !Array.isArray(model.admin_role_names) || model.admin_role_names.filter(Boolean).length === 0
        },
        missingUserRoles() {
            const model = this.currentLicenceModel
            if (!model || !model.user_licence_enabled) return false
            return !Array.isArray(model.user_role_names) || model.user_role_names.filter(Boolean).length === 0
        },
    },

    methods: {
        openSchoolAssignment(licence, triggerElement) {
            this.captureDialogTrigger(triggerElement)
            this.schoolAssignmentLicence = licence
            this.schoolAssignmentSchoolId = null
            this.schoolAssignmentValidUntil = null
            this.schoolAssignmentDateOpen = false
            this.schoolAssignmentError = ''
            this.schoolAssignmentDateErrors = []
            this.schoolAssignmentOpen = true
            this.loadSchoolAssignmentOptions()
        },
        async loadSchoolAssignmentOptions() {
            this.schoolAssignmentRequest?.abort()
            const request = new AbortController()
            const licenceId = Number(this.schoolAssignmentLicence.id)
            this.schoolAssignmentRequest = request
            this.schoolAssignmentLoading = true
            this.schoolAssignmentLoadError = false
            this.schoolAssignmentOptions = []

            try {
                const options = []
                let lastPage = 1
                for (let page = 1; page <= lastPage; page += 1) {
                    const { data } = await axios.get(schoolsIndex.url({ query: { page } }), { signal: request.signal })
                    if (request.signal.aborted) return

                    for (const school of data.data) {
                        if (school.licences.some((licence) => Number(licence.id) === licenceId)) continue
                        const name = school.long_name || school.short_name || `Schule #${school.id}`
                        options.push({
                            value: school.id,
                            title: school.short_name && school.short_name !== name ? `${name} (${school.short_name})` : name,
                        })
                    }
                    lastPage = data.meta.last_page
                }
                this.schoolAssignmentOptions = options
            } catch {
                if (!request.signal.aborted) this.schoolAssignmentLoadError = true
            } finally {
                if (!request.signal.aborted) this.schoolAssignmentLoading = false
            }
        },
        async saveSchoolAssignment() {
            if (!this.canSaveSchoolAssignment) return

            const licence = this.schoolAssignmentLicence
            this.schoolAssignmentSaving = true
            this.schoolAssignmentError = ''
            this.schoolAssignmentDateErrors = []

            try {
                await axios.post(addSchoolLicence.url(), {
                    data: {
                        school_id: this.schoolAssignmentSchoolId,
                        licence_id: licence.id,
                        valid_until: this.schoolAssignmentValidUntil || null,
                        only_unassigned: true,
                    },
                })
            } catch (error) {
                const response = error.response
                this.schoolAssignmentError = response?.status === 409
                    ? response.data?.message || 'Die Lizenz konnte nicht zugeordnet werden.'
                    : 'Die Lizenz konnte nicht zugeordnet werden. Versuche es erneut.'
                this.schoolAssignmentDateErrors = response?.data?.errors?.['data.valid_until'] ?? []
                this.schoolAssignmentSaving = false
                if ([404, 409].includes(response?.status) || response?.data?.errors?.['data.school_id']) {
                    this.schoolAssignmentSchoolId = null
                    await this.loadSchoolAssignmentOptions()
                }
                return
            }

            this.schoolAssignmentSaving = false
            this.schoolAssignmentOpen = false
            const row = this.licences.find((item) => item.id === licence.id)
            if (row) {
                row.has_school_assignments = true
                row.is_in_use = true
                row.licence_type_locked = true
            }
            useNotificationStore().notify({ message: 'Lizenz wurde der Schule zugeordnet.' })
        },
        isSchoolLicence(licence) {
            return licence.licence_type === 'school'
                || (!licence.licence_type && this.licenceModelFor(licence).school_licence_enabled)
        },
        async showAssignedSchools(licence, triggerElement) {
            this.captureDialogTrigger(triggerElement)
            this.schoolsRequest?.abort()
            const request = new AbortController()
            this.schoolsRequest = request
            this.schoolsDialogLicenceName = licence.name
            this.assignedSchools = null
            this.schoolsLoadError = false
            this.schoolsDialogStep = 'list'
            this.schoolsRevokeResult = ''
            this.schoolRevokeFailures = []
            this.confirmedRevokeSchools = []
            this.selectedSchoolLicenceIds = []
            this.schoolsDialogOpen = true

            try {
                const { data } = await axios.get(showLicence.url(licence.id), { signal: request.signal })
                if (request.signal.aborted) return

                if (Array.isArray(data?.schools)) {
                    this.assignedSchools = data.schools
                } else {
                    this.schoolsLoadError = true
                }
            } catch {
                if (!request.signal.aborted) this.schoolsLoadError = true
            }
        },
        schoolLicenceId(school) {
            const id = school?.school_licence_id
            const numericId = typeof id === 'string' && id.trim() !== '' ? Number(id) : id
            return Number.isInteger(numericId) && numericId > 0 ? numericId : null
        },
        isSchoolSelectable(school) {
            return school?.can_revoke === true && this.schoolLicenceId(school) !== null
        },
        isSchoolLicenceSelected(school) {
            const id = this.schoolLicenceId(school)
            return id !== null && this.selectedSchoolLicenceIds.includes(id)
        },
        schoolRowKey(school, index) {
            const id = this.schoolLicenceId(school)
            return id !== null ? `school-licence-${id}` : `school-row-${index}-${school?.id ?? 'unknown'}`
        },
        schoolLockHint(school) {
            if (school?.can_revoke === false) return 'Benutzerlizenzen vorhanden'
            return 'Zuordnung nicht entziehbar'
        },
        schoolStatusLabel(school) {
            const rawValue = school?.valid_until
            if (rawValue === null || rawValue === undefined || String(rawValue).trim() === '') {
                return 'Unbefristet'
            }

            const date = String(rawValue).trim()
            const matches = date.match(/^(\d{4})-(\d{2})-(\d{2})$/)
            const expiryDay = Date.parse(date)
            if (!matches || !Number.isFinite(expiryDay) || new Date(expiryDay).toISOString().slice(0, 10) !== date) {
                return 'Laufzeit unbekannt'
            }

            const [, year, month, day] = matches
            const remainingDays = (expiryDay - Date.parse(applicationDate())) / 86_400_000
            const formattedDate = `${day}.${month}.${year}`

            if (remainingDays < 0) return `Abgelaufen (bis ${formattedDate})`
            if (remainingDays === 0) return `Läuft heute ab (${formattedDate})`
            if (remainingDays === 1) return `Gültig bis ${formattedDate} · noch 1 Tag`
            return `Gültig bis ${formattedDate} · noch ${remainingDays} Tage`
        },
        schoolRevokeErrorFor(school) {
            const id = this.schoolLicenceId(school)
            const failure = this.schoolRevokeFailures.find((item) => item.school_licence_id === id)
            return failure ? failure.message : ''
        },
        toggleSchoolLicenceSelection(school, value) {
            if (this.schoolsRevokeBusy || !this.isSchoolSelectable(school)) return
            const id = this.schoolLicenceId(school)
            const nextIds = this.selectedSchoolLicenceIds.filter((selectedId) => selectedId !== id)
            if (value === true) nextIds.push(id)
            this.selectedSchoolLicenceIds = nextIds
        },
        toggleAllSelectableSchools(value) {
            if (this.schoolsRevokeBusy || this.selectableSchools.length === 0) return
            this.selectedSchoolLicenceIds = value === true ? this.selectableSchools.map((school) => this.schoolLicenceId(school)) : []
        },
        resetSchoolRevokeSelection() {
            this.selectedSchoolLicenceIds = []
            this.confirmedRevokeSchools = []
            this.schoolsDialogStep = 'list'
        },
        closeSchoolsDialog() {
            if (this.schoolsRevokeBusy) return
            this.schoolsDialogOpen = false
        },
        startSchoolRevokeReview() {
            if (this.schoolsRevokeBusy || this.selectedSchools.length === 0) return
            this.confirmedRevokeSchools = this.selectedSchools.map((school) => ({
                school_licence_id: this.schoolLicenceId(school),
                long_name: school.long_name,
            }))
            this.schoolsDialogStep = 'confirm'
        },
        cancelSchoolRevokeReview() {
            if (this.schoolsRevokeBusy) return
            this.confirmedRevokeSchools = []
            this.schoolsDialogStep = 'list'
        },
        async confirmSchoolRevoke() {
            if (this.schoolsRevokeBusy || this.schoolsDialogStep !== 'confirm') return
            const targets = this.confirmedRevokeSchools.filter((target) =>
                this.assignedSchools?.some(
                    (school) => this.isSchoolSelectable(school) && this.schoolLicenceId(school) === target.school_licence_id
                )
            )
            if (targets.length === 0) {
                this.cancelSchoolRevokeReview()
                return
            }

            this.schoolsRevokeBusy = true
            const succeededIds = []
            const failures = []

            try {
                for (const target of targets) {
                    try {
                        await axios.post(deleteSchoolLicence.url(), { school_licence_id: target.school_licence_id })
                        succeededIds.push(target.school_licence_id)
                    } catch (error) {
                        const serverMessage = error?.response?.data?.message
                        failures.push({
                            school_licence_id: target.school_licence_id,
                            name: target.long_name,
                            message: typeof serverMessage === 'string' && serverMessage.trim() !== '' ? serverMessage : 'Entzug fehlgeschlagen.',
                        })
                    }
                }

                if (succeededIds.length > 0) {
                    const currentPage = this.safeMeta?.current_page ?? 1
                    try {
                        await this.licenceStore?.index?.(currentPage)
                    } catch {
                        // Der Entzug war erfolgreich; ein fehlgeschlagener Katalog-Refresh bleibt ohne Folge für die Ergebnisanzeige.
                    }

                    if (typeof this.adminStore?.loadConfig === 'function') {
                        try {
                            await this.adminStore.loadConfig()
                        } catch {
                            // Konfigurations-Refresh ist Diagnose; bestehendes Ergebnis und Teilfehler bleiben erhalten.
                        }
                    }
                }

                if (Array.isArray(this.assignedSchools)) {
                    this.assignedSchools = this.assignedSchools.filter(
                        (school) => !succeededIds.includes(this.schoolLicenceId(school))
                    )
                }

                this.schoolRevokeFailures = failures
                const successCount = succeededIds.length
                const failureCount = failures.length
                if (failureCount === 0) {
                    this.schoolsRevokeResult = `${successCount} ${successCount === 1 ? 'Lizenz' : 'Lizenzen'} entzogen.`
                } else {
                    this.schoolsRevokeResult = `${successCount} ${successCount === 1 ? 'Lizenz' : 'Lizenzen'} entzogen, ${failureCount} ${failureCount === 1 ? 'Entzug fehlgeschlagen' : 'Entzüge fehlgeschlagen'}.`
                }
            } finally {
                this.selectedSchoolLicenceIds = []
                this.confirmedRevokeSchools = []
                this.schoolsDialogStep = 'list'
                this.schoolsRevokeBusy = false
            }
        },
        selectLicence(licenceId) {
            if (licenceId === null || licenceId === undefined || licenceId === '') {
                this.selected_licences = []
                return
            }

            this.selected_licences = [licenceId]
        },
        captureDialogTrigger(triggerElement) {
            this.dialogTriggerElement = triggerElement && typeof triggerElement.focus === 'function' ? triggerElement : null
        },
        restoreDialogFocus() {
            const triggerElement = this.dialogTriggerElement
            this.dialogTriggerElement = null

            if (triggerElement && triggerElement.isConnected && !triggerElement.disabled && typeof triggerElement.focus === 'function') {
                triggerElement.focus({ preventScroll: true })
                return
            }

            const createButton = this.$el?.querySelector?.('#licences-create-btn')
            if (createButton && typeof createButton.focus === 'function') {
                createButton.focus({ preventScroll: true })
            }
        },
        deleteLicence(licenceId = this.selectedLicenceId, triggerElement = null) {
            if (!licenceId) return
            if (this.licences.find((item) => item.id === licenceId)?.is_in_use === true) return
            this.captureDialogTrigger(triggerElement)
            this.selectLicence(licenceId)
            this.action = 'delete_licence'
        },
        async doDeleteLicences(ids) {
            if (this.is_uploading) return
            const targetIds = Array.isArray(ids) && ids.length > 0 ? [ids[0]] : this.selectedLicenceId ? [this.selectedLicenceId] : []
            if (targetIds.length === 0) return
            if (this.licences.find((item) => item.id === targetIds[0])?.is_in_use === true) return

            this.is_uploading = true
            try {
                if (!(await this.licenceStore.deleteLicence(targetIds))) return
                this.selected_licences = []
                await this.licenceStore.index()
                this.action = ''
            } finally {
                this.is_uploading = false
            }
        },
        async searchLicences() {
            if (this.is_searching || !this.licenceStore) return
            this.is_searching = true
            try {
                this.selected_licences = []
                await this.licenceStore.index(1)
            } finally {
                this.is_searching = false
            }
        },
        async clearLicenceSearch() {
            if (this.is_searching || !this.licenceStore) return
            this.is_searching = true
            try {
                this.search_string = ''
                this.selected_licences = []
                await this.licenceStore.index(1)
            } finally {
                this.is_searching = false
            }
        },
        async saveLicence(data) {
            if (this.is_uploading || !this.$refs.form) return
            this.is_uploading = true
            try {
                this.is_valid = false
                this.normalizeLicenceDayMonthField('start_day_month')
                const validationResult = await this.$refs.form.validate()
                const isValid =
                    typeof validationResult === 'object' && validationResult !== null && Object.prototype.hasOwnProperty.call(validationResult, 'valid')
                        ? !!validationResult.valid
                        : !!this.is_valid
                this.is_valid = isValid
                if (!isValid) return

                const payload = { ...data }
                if (data?.licence_type_locked === true || (payload.licence_type !== 'school' && payload.licence_type !== 'user')) {
                    delete payload.licence_type
                }

                if (payload.id) {
                    if (!(await this.licenceStore.update(payload))) return
                } else {
                    if (!(await this.licenceStore.store(payload))) return
                }
                this.data = {}
                this.action = ''
            } finally {
                this.is_uploading = false
            }
        },
        createLicence(triggerElement = null) {
            this.captureDialogTrigger(triggerElement)
            this.data = {
                is_selectable: true,
                start_day_month: '01.08.',
                licence_type: this.schoolOnly ? 'school' : null,
            }
            this.action = 'create_licence'
        },
        editLicence(licence_id, triggerElement = null) {
            const licence = this.licences.find((s) => s.id === licence_id)
            if (!licence) return
            this.captureDialogTrigger(triggerElement)
            this.selectLicence(licence_id)
            this.data = JSON.parse(JSON.stringify(licence))
            if (licence.licence_type !== 'school' && licence.licence_type !== 'user') {
                delete this.data.licence_type
            }
            this.action = 'edit_licence'
        },
        async openLicenceModel(licenceId = this.selectedLicenceId, triggerElement = null) {
            if (!licenceId) return
            this.captureDialogTrigger(triggerElement)
            this.selectLicence(licenceId)
            const licence = this.licences.find((item) => item.id === licenceId)
            this.licence_models[licenceId] = this.normalizeLicenceModel(licence?.licence_model || null)
            this.action = 'licence_model'
            if (this.availableRoles.length === 0 && this.roleStore) {
                await this.roleStore.loadRoles()
            }
        },
        closeLicenceModel() {
            this.action = ''
        },
        async saveCurrentLicenceModel() {
            if (this.is_saving_licence_model) return
            const licenceId = this.selectedLicenceId
            if (!licenceId || !this.currentLicenceModel || !this.$refs.licenceModelForm) return
            this.is_saving_licence_model = true
            try {
                this.is_licence_model_valid = false
                const validationResult = await this.$refs.licenceModelForm.validate()
                const isValid =
                    typeof validationResult === 'object' && validationResult !== null && Object.prototype.hasOwnProperty.call(validationResult, 'valid')
                        ? !!validationResult.valid
                        : validationResult !== false
                this.is_licence_model_valid = isValid
                if (!isValid || (!this.schoolOnly && (this.missingAdminRoles || this.missingUserRoles))) return

                const payload = this.normalizeLicenceModel(this.currentLicenceModel)
                const saved = await this.licenceStore.saveLicenceModel(licenceId, payload)
                if (!saved) return

                this.licence_models[licenceId] = this.normalizeLicenceModel(saved.licence_model || null)
                this.closeLicenceModel()
            } finally {
                this.is_saving_licence_model = false
            }
        },
        abort() {
            this.action = ''
        },
        onSelectedLicencesUpdate(value) {
            if (!Array.isArray(value)) {
                this.selected_licences = []
                return
            }

            if (value.length <= 1) {
                this.selected_licences = value
                return
            }

            this.selected_licences = [value[value.length - 1]]
        },
        isSelectedLicence(id) {
            return this.selected_licences.includes(id)
        },
        setTierEnabled(tierKey, value) {
            if (tierKey === 'school') {
                this.setSchoolLicenceEnabled(value)
            } else if (tierKey === 'admin') {
                this.setAdminLicenceEnabled(value)
            } else if (tierKey === 'user') {
                this.setUserLicenceEnabled(value)
            }
        },
        setSchoolLicenceEnabled(value) {
            if (typeof value !== 'boolean') return
            if (!this.currentLicenceModel) return
            this.currentLicenceModel.school_licence_enabled = value
        },
        setAdminLicenceEnabled(value) {
            if (typeof value !== 'boolean') return
            if (!this.currentLicenceModel) return
            this.currentLicenceModel.admin_licence_enabled = value
        },
        setUserLicenceEnabled(value) {
            if (typeof value !== 'boolean') return
            if (!this.currentLicenceModel) return
            this.currentLicenceModel.user_licence_enabled = value
        },
        setStorageEnabled(layerName, value) {
            if (typeof value !== 'boolean') return
            if (!this.currentLicenceModel) return

            const normalizedLayerName = String(layerName ?? '').trim()
            if (!['school', 'admin', 'user'].includes(normalizedLayerName)) return

            this.currentLicenceModel[`${normalizedLayerName}_storage_enabled`] = value

            if (value) {
                return
            }

            this.currentLicenceModel[`${normalizedLayerName}_included_storage_gb`] = ''
            this.currentLicenceModel[`${normalizedLayerName}_extra_storage_step_gb`] = ''
            this.currentLicenceModel[`${normalizedLayerName}_extra_storage_step_price`] = ''
        },
        onAdminRolesSelected(values) {
            if (!this.currentLicenceModel) return
            const names = []
            for (const value of Array.isArray(values) ? values : []) {
                const name = String(value ?? '').trim()
                if (name && name !== '*' && !names.includes(name)) names.push(name)
            }
            this.currentLicenceModel.admin_role_names = names
        },
        onUserRolesSelected(values) {
            if (!this.currentLicenceModel) return
            const selected = []
            for (const value of Array.isArray(values) ? values : []) {
                const name = String(value ?? '').trim()
                if (name && !selected.includes(name)) selected.push(name)
            }

            if (selected.includes('*')) {
                if (!this.usesAllUserRoles() || selected.length === 1) {
                    this.currentLicenceModel.user_role_names = ['*']
                } else {
                    this.currentLicenceModel.user_role_names = selected.filter((name) => name !== '*')
                }
                return
            }

            this.currentLicenceModel.user_role_names = selected
        },
        isAdminRoleSelected(roleName) {
            if (!this.currentLicenceModel) return false
            return this.currentLicenceModel.admin_role_names.includes(roleName)
        },
        toggleAdminRole(roleName) {
            if (!this.currentLicenceModel) return
            const roles = this.currentLicenceModel.admin_role_names
            const index = roles.indexOf(roleName)
            if (index >= 0) {
                roles.splice(index, 1)
                return
            }
            roles.push(roleName)
        },
        isUserRoleSelected(roleName) {
            if (!this.currentLicenceModel) return false
            if (this.usesAllUserRoles()) return true
            return this.currentLicenceModel.user_role_names.includes(roleName)
        },
        toggleUserRole(roleName) {
            if (!this.currentLicenceModel) return
            if (this.usesAllUserRoles()) {
                this.currentLicenceModel.user_role_names = []
            }
            const roles = this.currentLicenceModel.user_role_names
            const index = roles.indexOf(roleName)
            if (index >= 0) {
                roles.splice(index, 1)
                return
            }
            roles.push(roleName)
        },
        usesAllUserRoles() {
            if (!this.currentLicenceModel) return false
            return this.currentLicenceModel.user_role_names.includes('*')
        },
        selectAllUserRoles() {
            if (!this.currentLicenceModel) return
            this.currentLicenceModel.user_role_names = ['*']
        },
        licenceTypeLabel(licenceType) {
            if (licenceType === 'school') return 'Schullizenz'
            if (licenceType === 'user') return 'User-Lizenz'
            if (licenceType === 'mixed') return 'Schul- und User-Lizenz'
            return ''
        },
        licenceModelFor(licence) {
            return this.normalizeLicenceModel(licence?.licence_model || null)
        },
        hasVisibleOverviewLicenceBadges(licenceModel) {
            if (!licenceModel || typeof licenceModel !== 'object') {
                return false
            }

            return !!(licenceModel.school_licence_enabled || (!this.schoolOnly && (licenceModel.admin_licence_enabled || licenceModel.user_licence_enabled)))
        },
        sortedRoleNames(roleNames) {
            const roles = Array.isArray(roleNames) ? [...roleNames] : []
            if (roles.includes('*')) {
                return ['*']
            }
            return roles.sort((a, b) => String(a).localeCompare(String(b), 'de'))
        },
        displayRoleName(roleName) {
            return roleName === '*' ? 'Alle' : roleName
        },
        formatSelectedRoleNames(roleNames) {
            return this.sortedRoleNames(roleNames)
                .map((roleName) => this.displayRoleName(roleName))
                .join(', ')
        },
        toBool(value, fallback = false) {
            if (typeof value === 'boolean') {
                return value
            }

            if (typeof value === 'string') {
                const normalized = value.trim().toLowerCase()
                if (['1', 'true', 'yes', 'ja'].includes(normalized)) {
                    return true
                }
                if (['0', 'false', 'no', 'nein'].includes(normalized)) {
                    return false
                }
            }

            if (typeof value === 'number') {
                return value !== 0
            }

            return fallback
        },
        positiveIntegerOrNull() {
            return (value) => {
                const normalized = String(value ?? '').trim()
                return normalized === '' || /^[1-9][0-9]*$/.test(normalized) || 'Es muss sich um eine positive ganze Zahl handeln oder leer sein.'
            }
        },
        validDayMonth() {
            return (value) => this.isValidDayMonthValue(value) || 'Das Datum muss im Format TT.MM. angegeben werden.'
        },
        normalizeLicenceDayMonthField(fieldName) {
            if (!this.data || typeof this.data !== 'object') return
            this.data[fieldName] = this.normalizeDayMonthDisplayValue(this.data[fieldName])
        },
        normalizeDayMonthDisplayValue(value) {
            const parsed = this.parseDayMonthValue(value)
            if (!parsed) {
                return String(value ?? '').trim()
            }

            return `${String(parsed.day).padStart(2, '0')}.${String(parsed.month).padStart(2, '0')}.`
        },
        isValidDayMonthValue(value) {
            return this.parseDayMonthValue(value) !== null
        },
        parseDayMonthValue(value) {
            if (typeof value !== 'string') {
                return null
            }

            const normalized = value.trim()
            const matches = normalized.match(/^(0[1-9]|[12][0-9]|3[01])\.(0[1-9]|1[0-2])\.?$/)
            if (!matches) {
                return null
            }

            const day = Number(matches[1])
            const month = Number(matches[2])
            const maxDay = new Date(2001, month, 0).getDate()
            if (day > maxDay) {
                return null
            }

            return { day, month }
        },
        overviewPriceLabel(priceValue, period = 'year') {
            const normalized = String(priceValue ?? '').trim()
            if (normalized === '') {
                return ''
            }

            return period === 'month' ? `EUR ${normalized} / Monat` : `EUR ${normalized} / Jahr`
        },
        overviewDateRangeLabel(startDayMonth, endDayMonth) {
            const normalizedStartDayMonth = String(startDayMonth ?? '').trim()
            const normalizedEndDayMonth = String(endDayMonth ?? '').trim()
            const resolvedEndDayMonth =
                normalizedEndDayMonth !== '' ? normalizedEndDayMonth : this.derivePreviousDayMonthDisplayValue(startDayMonth)

            if (normalizedStartDayMonth === '' && resolvedEndDayMonth === '') {
                return ''
            }

            if (normalizedStartDayMonth !== '' && resolvedEndDayMonth !== '') {
                return `Zeitraum: ${normalizedStartDayMonth} - ${resolvedEndDayMonth}`
            }

            if (normalizedStartDayMonth !== '') {
                return `Zeitraum: ${normalizedStartDayMonth}`
            }

            return `Zeitraum: ${resolvedEndDayMonth}`
        },
        derivePreviousDayMonthDisplayValue(value) {
            const parsed = this.parseDayMonthValue(value)
            if (!parsed) {
                return ''
            }

            const currentDate = new Date(2001, parsed.month - 1, parsed.day)
            currentDate.setDate(currentDate.getDate() - 1)

            return `${String(currentDate.getDate()).padStart(2, '0')}.${String(currentDate.getMonth() + 1).padStart(2, '0')}.`
        },
        overviewStorageTariffLabel(layerName, licenceModel) {
            const normalizedLayerName = String(layerName ?? '').trim()
            if (!normalizedLayerName || !licenceModel || typeof licenceModel !== 'object') {
                return ''
            }

            const includedStorage = String(licenceModel[`${normalizedLayerName}_included_storage_gb`] ?? '').trim()
            const extraStorageStep = String(licenceModel[`${normalizedLayerName}_extra_storage_step_gb`] ?? '').trim()
            const extraStorageStepPrice = String(licenceModel[`${normalizedLayerName}_extra_storage_step_price`] ?? '').trim()

            if (includedStorage === '' || extraStorageStep === '' || extraStorageStepPrice === '') {
                return ''
            }

            return `inkl. ${includedStorage} GB, + EUR ${extraStorageStepPrice} / ${extraStorageStep} GB`
        },
        hasStorageTariffConfigured(layerName, licenceModel) {
            const normalizedLayerName = String(layerName ?? '').trim()
            if (!normalizedLayerName || !licenceModel || typeof licenceModel !== 'object') {
                return false
            }

            return [
                `${normalizedLayerName}_included_storage_gb`,
                `${normalizedLayerName}_extra_storage_step_gb`,
                `${normalizedLayerName}_extra_storage_step_price`,
            ].some((fieldName) => String(licenceModel[fieldName] ?? '').trim() !== '')
        },
        normalizeLicenceModel(licenceModel) {
            const fallback = {
                school_licence_enabled: true,
                school_price_per_year: '',
                school_storage_enabled: false,
                school_included_storage_gb: '',
                school_extra_storage_step_gb: '',
                school_extra_storage_step_price: '',
                admin_licence_enabled: false,
                admin_price_per_year: '',
                admin_role_names: [],
                admin_storage_enabled: false,
                admin_included_storage_gb: '',
                admin_extra_storage_step_gb: '',
                admin_extra_storage_step_price: '',
                user_licence_enabled: false,
                user_price_per_year: '',
                user_role_names: [],
                user_storage_enabled: false,
                user_included_storage_gb: '',
                user_extra_storage_step_gb: '',
                user_extra_storage_step_price: '',
            }

            if (typeof licenceModel === 'string') {
                try {
                    licenceModel = JSON.parse(licenceModel)
                } catch (_) {
                    return fallback
                }
            }

            if (!licenceModel || typeof licenceModel !== 'object') return fallback

            const normalizeRoleNames = (roleNames) => {
                const normalizedRoles = []
                for (const roleName of Array.isArray(roleNames) ? roleNames : []) {
                    if (typeof roleName !== 'string') continue
                    const trimmed = roleName.trim()
                    if (!trimmed || normalizedRoles.includes(trimmed)) continue
                    if (trimmed === '*') {
                        return ['*']
                    }
                    normalizedRoles.push(trimmed)
                }
                return normalizedRoles
            }

            if ('school_licence_enabled' in licenceModel || 'admin_licence_enabled' in licenceModel || 'user_licence_enabled' in licenceModel) {
                const normalizedSchoolIncludedStorage = typeof licenceModel.school_included_storage_gb === 'string'
                    ? licenceModel.school_included_storage_gb
                    : (licenceModel.school_included_storage_gb ?? '').toString()
                const normalizedSchoolExtraStorageStep = typeof licenceModel.school_extra_storage_step_gb === 'string'
                    ? licenceModel.school_extra_storage_step_gb
                    : (licenceModel.school_extra_storage_step_gb ?? '').toString()
                const normalizedSchoolExtraStorageStepPrice = typeof licenceModel.school_extra_storage_step_price === 'string'
                    ? licenceModel.school_extra_storage_step_price
                    : (licenceModel.school_extra_storage_step_price ?? '').toString()
                const normalizedAdminIncludedStorage = typeof licenceModel.admin_included_storage_gb === 'string'
                    ? licenceModel.admin_included_storage_gb
                    : (licenceModel.admin_included_storage_gb ?? '').toString()
                const normalizedAdminExtraStorageStep = typeof licenceModel.admin_extra_storage_step_gb === 'string'
                    ? licenceModel.admin_extra_storage_step_gb
                    : (licenceModel.admin_extra_storage_step_gb ?? '').toString()
                const normalizedAdminExtraStorageStepPrice = typeof licenceModel.admin_extra_storage_step_price === 'string'
                    ? licenceModel.admin_extra_storage_step_price
                    : (licenceModel.admin_extra_storage_step_price ?? '').toString()
                const normalizedUserIncludedStorage = typeof licenceModel.user_included_storage_gb === 'string'
                    ? licenceModel.user_included_storage_gb
                    : (licenceModel.user_included_storage_gb ?? '').toString()
                const normalizedUserExtraStorageStep = typeof licenceModel.user_extra_storage_step_gb === 'string'
                    ? licenceModel.user_extra_storage_step_gb
                    : (licenceModel.user_extra_storage_step_gb ?? '').toString()
                const normalizedUserExtraStorageStepPrice = typeof licenceModel.user_extra_storage_step_price === 'string'
                    ? licenceModel.user_extra_storage_step_price
                    : (licenceModel.user_extra_storage_step_price ?? '').toString()

                return {
                    school_licence_enabled: this.toBool(licenceModel.school_licence_enabled, true),
                    school_price_per_year:
                        typeof licenceModel.school_price_per_year === 'string'
                            ? licenceModel.school_price_per_year
                            : (licenceModel.school_price_per_year ?? '').toString(),
                    school_storage_enabled: this.hasStorageTariffConfigured('school', {
                        school_included_storage_gb: normalizedSchoolIncludedStorage,
                        school_extra_storage_step_gb: normalizedSchoolExtraStorageStep,
                        school_extra_storage_step_price: normalizedSchoolExtraStorageStepPrice,
                    }),
                    school_included_storage_gb: normalizedSchoolIncludedStorage,
                    school_extra_storage_step_gb: normalizedSchoolExtraStorageStep,
                    school_extra_storage_step_price: normalizedSchoolExtraStorageStepPrice,
                    admin_licence_enabled: this.toBool(licenceModel.admin_licence_enabled, false),
                    admin_price_per_year:
                        typeof licenceModel.admin_price_per_year === 'string'
                            ? licenceModel.admin_price_per_year
                            : (licenceModel.admin_price_per_year ?? '').toString(),
                    admin_role_names: normalizeRoleNames(licenceModel.admin_role_names),
                    admin_storage_enabled: this.hasStorageTariffConfigured('admin', {
                        admin_included_storage_gb: normalizedAdminIncludedStorage,
                        admin_extra_storage_step_gb: normalizedAdminExtraStorageStep,
                        admin_extra_storage_step_price: normalizedAdminExtraStorageStepPrice,
                    }),
                    admin_included_storage_gb: normalizedAdminIncludedStorage,
                    admin_extra_storage_step_gb: normalizedAdminExtraStorageStep,
                    admin_extra_storage_step_price: normalizedAdminExtraStorageStepPrice,
                    user_licence_enabled: this.toBool(licenceModel.user_licence_enabled, false),
                    user_price_per_year:
                        typeof licenceModel.user_price_per_year === 'string'
                            ? licenceModel.user_price_per_year
                            : (licenceModel.user_price_per_year ?? '').toString(),
                    user_role_names: normalizeRoleNames(licenceModel.user_role_names),
                    user_storage_enabled: this.hasStorageTariffConfigured('user', {
                        user_included_storage_gb: normalizedUserIncludedStorage,
                        user_extra_storage_step_gb: normalizedUserExtraStorageStep,
                        user_extra_storage_step_price: normalizedUserExtraStorageStepPrice,
                    }),
                    user_included_storage_gb: normalizedUserIncludedStorage,
                    user_extra_storage_step_gb: normalizedUserExtraStorageStep,
                    user_extra_storage_step_price: normalizedUserExtraStorageStepPrice,
                }
            }

            const affectedRoles = normalizeRoleNames(licenceModel.affected_roles)
            const rawMap =
                licenceModel.user_licence_required_by_role && typeof licenceModel.user_licence_required_by_role === 'object'
                    ? licenceModel.user_licence_required_by_role
                    : {}
            const requiredRoleNames = affectedRoles.filter((roleName) => !!rawMap[roleName])
            const adminRoleNames = requiredRoleNames.filter((roleName) => this.looksLikeAdminRoleName(roleName))
            const userRoleNames = requiredRoleNames.filter((roleName) => !this.looksLikeAdminRoleName(roleName))

            return {
                school_licence_enabled: this.toBool(licenceModel.school_licence_required, true),
                school_price_per_year: '',
                school_storage_enabled: false,
                school_included_storage_gb: '',
                school_extra_storage_step_gb: '',
                school_extra_storage_step_price: '',
                admin_licence_enabled: adminRoleNames.length > 0,
                admin_price_per_year: '',
                admin_role_names: adminRoleNames,
                admin_storage_enabled: false,
                admin_included_storage_gb: '',
                admin_extra_storage_step_gb: '',
                admin_extra_storage_step_price: '',
                user_licence_enabled: userRoleNames.length > 0,
                user_price_per_year: '',
                user_role_names: userRoleNames,
                user_storage_enabled: false,
                user_included_storage_gb: '',
                user_extra_storage_step_gb: '',
                user_extra_storage_step_price: '',
            }
        },
        looksLikeAdminRoleName(roleName) {
            const normalized = String(roleName || '')
                .trim()
                .toLowerCase()

            return normalized.includes('admin') || normalized === 'super_admin'
        },
    },
}
</script>

<style scoped>
.licences-page {
    width: 100%;
    min-width: 0;
    max-width: 1100px;
    padding: 4px 0 24px;
    color: #25332c;
}

.licences-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 12px;
    margin-bottom: 8px;
}

.licences-header__title-group {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 6px 12px;
    min-width: 0;
}

.licences-heading {
    margin: 0;
    font-size: 1.15rem;
    font-weight: 650;
    line-height: 1.2;
    color: #1f2d27;
}

.licences-count {
    font-size: 0.9rem;
    color: #65716c;
}

.licence-action-btn {
    min-height: 44px;
    max-width: 100%;
    font-weight: 600;
}

.licence-action-btn:focus-visible,
.licence-dialog-close:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.licences-search {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 4px 8px;
    max-width: 640px;
    margin-bottom: 12px;
}

.licences-search__field {
    flex: 1 1 220px;
    min-width: 0;
}

.licences-search__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}

.licences-sheet {
    border: 1px solid #e2e7ee;
    border-radius: 12px;
    background: #ffffff;
    box-shadow: 0 2px 10px rgb(24 34 48 / 3%);
}

.licences-empty {
    padding: 20px 18px;
    color: #65716c;
    font-size: 0.95rem;
}

.licences-list {
    list-style: none;
    margin: 0;
    padding: 0;
}

.licence-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 16px;
    padding: 8px 16px;
    border-bottom: 1px solid var(--v4-line, #edf0f4);
    min-width: 0;
}

.licence-row:last-child {
    border-bottom: 0;
}

.licence-row__identity {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    flex: 1 1 320px;
    min-width: 0;
}

.licence-row__symbol {
    display: grid;
    place-items: center;
    flex: 0 0 36px;
    height: 36px;
    border-radius: 9px;
    background: var(--v4-school-tint, #e6f3eb);
    color: var(--v4-school-ink, #1d5c44);
}

.licence-row__copy {
    min-width: 0;
    overflow-wrap: anywhere;
}

.licence-row__title {
    margin: 0;
    font-size: 1rem;
    font-weight: 650;
    line-height: 1.25;
    color: #1f2d27;
}

.licence-row__description,
.licence-row__meta {
    margin: 2px 0 0;
    font-size: 0.85rem;
    line-height: 1.35;
    color: #65716c;
}

.licence-row__meta,
.licence-row__types {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 8px;
}

.licence-type-chip {
    font-weight: 600;
}

.licence-row__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    max-width: 100%;
}

.licence-row__actions .licence-action-btn {
    min-height: 44px;
    min-width: 0;
    padding: 0 10px;
    font-size: 0.85rem;
    font-weight: 500;
    letter-spacing: 0;
    text-transform: none;
    white-space: nowrap;
}

.licence-row__actions .licence-action-btn :deep(.v-btn__content) {
    letter-spacing: 0;
    white-space: nowrap;
}

.licence-delete-btn {
    font-weight: 500;
}

.licences-pagination {
    margin-top: 12px;
    padding: 12px 14px;
    border: 1px solid #e2e7ee;
    border-radius: 12px;
    background: #ffffff;
}

.licences-pagination :deep(.v-btn) {
    min-width: 40px;
    min-height: 40px;
}

.licence-dialog-card {
    display: flex;
    flex-direction: column;
    max-height: calc(100dvh - 48px);
    overflow: hidden;
    background: #ffffff;
}

.licence-dialog-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 18px 20px 14px;
    border-bottom: 1px solid #e8ecf1;
    flex: 0 0 auto;
}

.licence-dialog-head__text {
    min-width: 0;
}

.licence-dialog-title {
    margin: 0;
    font-size: 1.2rem;
    font-weight: 650;
    line-height: 1.3;
    color: #1f2d27;
    overflow-wrap: anywhere;
}

.licence-dialog-subtitle {
    margin: 3px 0 0;
    font-size: 0.9rem;
    color: #65716c;
    overflow-wrap: anywhere;
}

.licence-dialog-close {
    width: 44px;
    min-width: 44px;
    height: 44px;
    flex: 0 0 auto;
}

.licence-dialog-form {
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
    overflow: hidden;
}

.licence-dialog-body {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto !important;
    padding: 18px 20px !important;
}

.licence-dialog-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    padding: 12px 20px;
    border-top: 1px solid #e8ecf1;
    background: #ffffff;
    flex: 0 0 auto;
}

.licence-form-group + .licence-form-group {
    margin-top: 8px;
    padding-top: 16px;
    border-top: 1px solid #eef1f5;
}

.licence-form-group__title {
    margin: 0 0 12px;
    font-size: 0.95rem;
    font-weight: 650;
    color: #25332c;
}

.licence-form-note {
    margin: 0 0 8px;
    font-size: 0.85rem;
    line-height: 1.5;
    color: #65716c;
}

.licence-delete-copy {
    margin: 0 0 10px;
    font-size: 1rem;
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.licence-model-list {
    display: grid;
    gap: 14px;
}

.licence-model-tier {
    padding: 14px 16px;
    border: 1px solid #e2e7ee;
    border-radius: 10px;
    background: #ffffff;
    min-width: 0;
}

.licence-model-switch {
    margin-top: -6px;
}

.licence-model-tier__hint {
    margin: -4px 0 0;
    font-size: 0.88rem;
    line-height: 1.45;
    color: #65716c;
}

.licence-model-tier__body {
    display: grid;
    gap: 12px;
    margin-top: 14px;
    padding-top: 14px;
    border-top: 1px solid #eef1f5;
}

.licence-role-group {
    min-width: 0;
}

.licence-role-actions {
    margin-top: 4px;
}

.licence-inline-error {
    margin: 6px 0 0;
    font-size: 0.86rem;
    line-height: 1.45;
    color: rgb(var(--v-theme-error));
}

.licence-schools-body {
    overflow-x: hidden !important;
}

.licence-schools-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 16px;
    padding: 8px 12px;
    margin-bottom: 0;
    border: 1px solid #dce6ef;
    border-radius: 10px 10px 0 0;
    background: #f1f6fb;
}

.licence-schools-select-all {
    flex: 0 1 auto;
    min-width: 0;
}

.licence-schools-count {
    margin-left: auto;
    font-size: 0.88rem;
    color: #4d6477;
}

.licence-schools-scanlist {
    list-style: none;
    margin: 0;
    padding: 0;
    border: 1px solid #dce4ec;
    border-top: 0;
    border-radius: 0 0 10px 10px;
    overflow: hidden;
}

.licence-school-scanrow {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 8px 14px;
    min-width: 0;
    padding: 10px 14px 10px 8px;
    background: #ffffff;
    border-top: 1px solid #e6ecf1;
}

.licence-school-scanrow:first-child {
    border-top: 0;
}

.licence-school-scanrow--selected {
    background: #f0f7fc;
}

.licence-school-checkbox {
    margin: 0;
}

.licence-school-identity {
    display: flex;
    flex-direction: column;
    gap: 3px;
    min-width: 0;
}

.licence-school-name {
    font-size: 0.95rem;
    font-weight: 600;
    line-height: 1.4;
    color: #1f2d3a;
    overflow-wrap: anywhere;
}

.licence-school-lock-hint {
    font-size: 0.82rem;
    line-height: 1.35;
    color: #65716c;
}

.licence-school-error {
    font-size: 0.82rem;
    line-height: 1.35;
    color: rgb(var(--v-theme-error));
    overflow-wrap: anywhere;
}

.licence-school-status {
    max-width: 220px;
    font-size: 0.85rem;
    line-height: 1.4;
    text-align: right;
    color: #2e4c62;
    overflow-wrap: anywhere;
}

.licence-revoke-result {
    margin-bottom: 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #f1f6fa;
    color: #245674;
    font-size: 0.9rem;
    overflow-wrap: anywhere;
}

.licence-revoke-result p {
    margin: 0;
}

.licence-revoke-failures {
    margin: 6px 0 0;
    padding-left: 20px;
}

.licence-revoke-review .licence-revoke-copy {
    margin: 0 0 12px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.licence-revoke-targets {
    margin: 0 0 14px;
    padding-left: 22px;
    overflow-wrap: anywhere;
}

.licence-revoke-targets li {
    padding: 3px 0;
}

@media (max-width: 640px) {
    .licences-header {
        align-items: flex-start;
    }

    .licence-row {
        padding-inline: 12px;
    }

    .licence-row__actions {
        width: 100%;
        justify-content: flex-start;
        gap: 6px;
    }

    .licence-row__actions .licence-action-btn {
        flex: 0 0 auto;
        width: auto;
    }

    .licence-dialog-head,
    .licence-dialog-body {
        padding-left: 14px !important;
        padding-right: 14px !important;
    }

    .licence-dialog-footer {
        padding: 10px 14px;
    }

    .licence-model-tier {
        padding: 12px;
    }

    .licence-schools-toolbar {
        padding: 8px 10px;
    }

    .licence-schools-count {
        margin-left: 0;
    }

    .licence-school-scanrow {
        grid-template-columns: auto minmax(0, 1fr);
        padding: 10px 10px 10px 6px;
    }

    .licence-school-status {
        grid-column: 2 / 3;
        max-width: none;
        text-align: left;
    }

    .licence-schools-select-all {
        max-width: 100%;
    }
}
</style>
