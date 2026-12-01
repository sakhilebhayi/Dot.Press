<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import DeleteUserForm from '@/Pages/Profile/Partials/DeleteUserForm.vue';
import DownloadMyDataForm from '@/Pages/Profile/Partials/DownloadMyDataForm.vue';
import EmailPreferencesForm from '@/Pages/Profile/Partials/EmailPreferencesForm.vue';
import LogoutOtherBrowserSessionsForm from '@/Pages/Profile/Partials/LogoutOtherBrowserSessionsForm.vue';
import TwoFactorAuthenticationForm from '@/Pages/Profile/Partials/TwoFactorAuthenticationForm.vue';
import UpdatePasswordForm from '@/Pages/Profile/Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from '@/Pages/Profile/Partials/UpdateProfileInformationForm.vue';

defineProps({
    confirmsTwoFactorAuthentication: Boolean,
    emailManagedByInfoDot: Boolean,
    sessions: Array,
});
</script>

<template>
    <AppLayout title="Profile">
        <UpdateProfileInformationForm v-if="$page.props.jetstream.canUpdateProfileInformation" :user="$page.props.auth.user" :email-managed="emailManagedByInfoDot" />

        <EmailPreferencesForm :user="$page.props.auth.user" />

        <UpdatePasswordForm v-if="$page.props.jetstream.canUpdatePassword" />

        <TwoFactorAuthenticationForm
            v-if="$page.props.jetstream.canManageTwoFactorAuthentication"
            :requires-confirmation="confirmsTwoFactorAuthentication"
        />

        <LogoutOtherBrowserSessionsForm :sessions="sessions" />

        <DownloadMyDataForm />

        <DeleteUserForm v-if="$page.props.jetstream.hasAccountDeletionFeatures" />
    </AppLayout>
</template>
