<template>
    <v-container fluid class="h-100 w-100 d-flex align-center justify-center" v-if="config">
        <v-card class="mx-auto" width="300">
            <v-img height="80px" :src="'/storage/images/' + config.logo" @click="homepage" class="hover"></v-img>
            <v-card-subtitle class="text-caption text-text">
                {{ config.version }}
            </v-card-subtitle>
            <v-card-title class="bg-secondary">
                E-Mail-Verifikation
            </v-card-title>
            <v-card-text v-if="!verification_step">
                <v-alert text="Wir prüfen jetzt Ihre E-Mail-Adresse. Bitte um kurze Geduld!" title="E-Mail-Verifikation"
                    type="info" variant="tonal" />
            </v-card-text>
            <v-card-text v-if="verification_step == 'VERIFICATION_SUCCESS'">
                <v-alert text="Die Überprüfung der E-Mail-Adresse war erfolgreich!" title="E-Mail-Verifikation"
                    type="success" variant="tonal" />
                <div class="my-2">Wenn Sie wollen, können Sie sich jetzt anmelden.</div>
                <v-btn block color="success" slim flat rounded="0" to="/admin/login">Zum Login</v-btn>
            </v-card-text>
            <v-card-text v-if="verification_step == 'ALREADY_VERIFIED'">
                <v-alert text="Ihre E-Mail-Adresse wurde bereits erfolgreich verifiziert!" title="E-Mail-Verifikation"
                    type="info" variant="tonal" />
                <div class="my-2">Wenn Sie wollen, können Sie sich jetzt anmelden.</div>
                <v-btn block color="success" slim flat rounded="0" to="/admin/login">Zum Login</v-btn>
            </v-card-text>
            <v-card-text v-if="verification_step == 'VERIFICATION_ERROR'">
                <v-alert text="Die Überprüfung der E-Mail-Adresse war nicht erfolgreich!" title="E-Mail-Verifikation"
                    type="error" variant="tonal" />
                <v-form @submit.prevent="sendVerificationEmailInitializedFromUser(email)">
                    <v-text-field v-model="email" label="E-Mail-Adresse" type="email" autocomplete="email" required />
                    <v-btn block color="success" slim flat rounded="0" type="submit" :disabled="!email">
                        Neuen Bestätigungslink anfordern
                    </v-btn>
                </v-form>
            </v-card-text>
            <v-card-text v-if="verification_step == 'EMAIL_SENT'">
                <v-alert text="Es wurde eine E-Mail zur Verifikation zugesandt. Bitte überprüfen Sie Ihre E-Mails."
                    title="E-Mail-Verifikation" type="info" variant="tonal" />
                <div class="my-2">Sie können dieses Fenster nun schließen!</div>
            </v-card-text>


        </v-card>

    </v-container>
</template>

<script>
import { mapWritableState } from "pinia";
import { useAdminStore } from "@/stores/admin/AdminStore";
import { useUserStore } from "@/stores/admin/UserStore";

export default {

    components: {},

    async beforeMount() {
        this.adminStore = useAdminStore();
        this.userStore = useUserStore();
        this.verification_step = null;
        const token = new URLSearchParams(this.$route.hash.slice(1)).get('token');
        if (this.$route.hash || Object.keys(this.$route.query).length) {
            await this.$router.replace({ path: this.$route.path });
        }
        const answer = token ? await this.userStore.emailVerification(token) : null;
        if (answer) this.verification_step = answer; else this.verification_step = "VERIFICATION_ERROR";


    },

    data() {
        return {
            adminStore: null,
            userStore: null,
            email: '',
            verification_step: null,
        };
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config', 'is_loading', 'error', 'api_response', 'load_config']),

    },

    methods: {

        async sendVerificationEmailInitializedFromUser(email) {
            const answer = await this.userStore.sendVerificationEmailInitializedFromUser(email);
            if (answer) this.verification_step = answer;

        },

        homepage() {
            window.location.href = "/";
        }



    },


}
</script>
