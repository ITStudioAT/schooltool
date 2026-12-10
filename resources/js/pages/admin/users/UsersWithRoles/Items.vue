<template>
    <v-container fluid class="admin-users-page ma-0 w-100 pa-2">
        <AdminCompactSectionHero class="mb-3" eyebrow="Benutzerverwaltung" title="Benutzer mit Rollen" />
        <!-- Menüleiste oben -->
        <v-row class="d-flex flex-row ga-2 mb-2 mt-0 w-100" no-gutters>
            <its-menu-button subtitle="Benutzer" icon="mdi-arrow-left" color="secondary" to="/admin/users" />
            <its-menu-button subtitle="Rollen" icon="mdi-arrow-left" color="secondary" to="/admin/users/roles" />
        </v-row>

        <!-- TABELLE -->
        <v-row class="w-100" no-gutters>
            <v-col cols="12" md="6" xl="4">
                <!--*********************************************
                * ITS-TABLE
                * title: title of the table ==> change this, what you want to be displayed, if one record is shown
                * search_options: All search option (=> see data-section <= may be changed) (dont change here)
                * model: the used model (dont change here)
                * multiple: If more records can be selected (=> see data-section <= may be changed) (dont change here)
                * data: The record for action (dont change here)
                * save_action signals that the table should save the current record
                * show_search_field: indicates if the search_field is displayed
                * If you dont want any search option, set search_options : [],
                *
                * EVENTS you may listen
                * @updated
                * @stored
                * @destroyed
                * @multiple_destroyed
                **********************************************-->
                <its-table :icon="icon" color="primary"
                    :title="is_show_or_edit && data ? data.id ? 'Rollen von ' + data.last_name + ' ' + data.first_name : title_new : title"
                    :search_options="search_options" :model="this.model" :multiple="this.multiple" :data="data"
                    :save_action="save_action"
                    :show_search_field="show_search_field" :reload="userWithRoleStore.reload">

                    <template v-slot:menu="{ selected_items }">
                        <v-card-text v-if="selected_items.length && selected_items.every(canDelete)" class="d-flex ga-2">
                            <v-btn prepend-icon="mdi-delete" color="error" @click="requestDeletion(selected_items)">
                                {{ selected_items.length }} ausgewählte Konten löschen
                            </v-btn>
                        </v-card-text>
                    </template>

                    <!-- Show item (=one line) -->
                    <template v-slot:content="{ item }">
                        <v-col cols="12" lg="6">{{ item.last_name + ' ' + (item.first_name || '')
                        }}</v-col>
                        <v-col cols="12" lg="6">{{ item.roles }}</v-col>
                    </template>

                    <!-- Menu for each item-->
                    <!-- You can comment out any of these actions or the whole template-->
                    <!-- You can add more actions, the selected item is in the var item -->
                    <template v-slot:actions="{ item }">
                        <v-btn icon="mdi-dots-horizontal" color="success" @click="show(item)"></v-btn>
                        <ImpersonateAccountButton :account="item" />
                        <v-btn v-if="canDelete(item)" icon="mdi-delete" color="error" aria-label="Konto löschen"
                            @click.stop="requestDeletion([item])" />
                    </template>

                    <!-- Show, Edit or New Record-->
                    <template v-slot:show="{ abortShow }" v-if="is_show_or_edit">
                        <!--ItemShow.vue -->
                        <item-show :item="data" :roles="userWithRoleStore.roles" @abortShow="is_show_or_edit = false"
                            @save="save" />
                    </template>

                </its-table>
            </v-col>
        </v-row>
        <ProfileSecurityConfirmation v-model="deleteConfirmation" purpose="admin-account-delete"
            :context="{ ids: deleteIds }" :title="`Konten löschen (${deleteIds.length})`" @confirmed="applyDeletion" />
    </v-container>
</template>
<script>
import AdminCompactSectionHero from '@/pages/admin/components/AdminCompactSectionHero.vue'
import { useUserWithRoleStore } from "@/stores/admin/UserWithRoleStore";
import ItsMenuButton from "@/pages/components/ItsMenuButton.vue";
import ItsTable from "@/pages/components/ItsTable.vue";
import ItemShow from "./ItemShow.vue";
import ImpersonateAccountButton from '@/pages/admin/components/ImpersonateAccountButton.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

export default {
    components: { AdminCompactSectionHero, ItsMenuButton, ItsTable, ItemShow, ImpersonateAccountButton, ProfileSecurityConfirmation },
    async beforeMount() {
        this.userWithRoleStore = useUserWithRoleStore();
        await this.userWithRoleStore.loadRoles();
        var search_option = {
            'type': 'toggle',
            'field': 'role',
            'options': [],
        }
        var i = 0;
        this.userWithRoleStore.roles.forEach(role => {
            if (i == 0) {
                search_option.options.push({ 'name': role.name, 'value': role.name, 'default': true });
            } else {
                search_option.options.push({ 'name': role.name, 'value': role.name });
            }

            i++;
        });
        search_option.options.push({ name: 'Ohne Rolle', value: '__no_role__', default: i === 0 })
        this.search_options.push(search_option);
    },



    data() {
        return {
            userWithRoleStore: null,
            model: 'users_with_roles', // The used model
            multiple: true, // multi-selection of records (for deletion)
            title: 'Benutzer mit Rollen', // Title, if all records are shown
            title_new: 'Neuer Benutzer', // Title for a new record
            icon: 'mdi-relation-one-to-many', // Icon shown directly before the title
            show_search_field: true, // Searach field should be shown
            /********************************************* 
             * The search_options represents the filters of the search request
             * Each search_option is displayed on the items-screen and the user may select it
             * 'type':
             *      toggle: Toggle-Button (one of the buttons must be pushed)
             * 'field': name of the field
             * 'options':
             *      'name': Name of the option
             *      'value': Value of the option
             *      'default':true: if the option is the default pushed option
             * 
             * If you dont want any search option, set search_options : [],
            **********************************************/

            search_options: [],
            save_action: 0,
            add_action: 0,
            is_show_or_edit: false,
            data: {},
            deleteIds: [],
            deleteConfirmation: false,
            event: null,


        };
    },

    methods: {



        save(data) {
            this.data = data;
            this.save_action++;
        },

        show(item) {
            this.data = item;
            this.is_show_or_edit = true;
        },

        add() {
            this.data = {};
            this.is_show_or_edit = true;
        },

        canDelete(item) {
            return Array.isArray(item.roles) && item.roles.length === 0
        },

        requestDeletion(items) {
            this.deleteIds = items.map(item => item.id)
            this.deleteConfirmation = true
        },

        async applyDeletion() {
            const ids = this.deleteIds
            this.deleteIds = []
            await this.userWithRoleStore.deleteConfirmed(ids)
        },

    }

}
</script>
