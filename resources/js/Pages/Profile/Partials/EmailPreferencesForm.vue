<script setup>
// EA-4 E-03: which optional emails this person gets. Everything still arrives in the header's notification centre; these
// switch only the email. Account and security mail has no switch.
import { useForm } from '@inertiajs/vue3';
import ActionMessage from '@/Components/ActionMessage.vue';
import Checkbox from '@/Components/Checkbox.vue';
import FormSection from '@/Components/FormSection.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';

const props = defineProps({
    user: { type: Object, required: true },
});

// a missing value means the default, which is on
const on = (v) => v !== false && v !== 0 && v !== '0';

const form = useForm({
    mentions: on(props.user.email_mentions),
    reviews: on(props.user.email_reviews),
    shares: on(props.user.email_shares),
});

const choices = [
    { key: 'mentions', label: 'Comments and mentions', hint: 'When someone mentions you in a comment.' },
    { key: 'reviews', label: 'Reviews', hint: 'When you are asked to review a deck, and when a review you asked for is decided.' },
    { key: 'shares', label: 'Shared decks', hint: 'When someone adds you to a deck.' },
];

const save = () => {
    form.put(route('profile.email-preferences'), { errorBag: 'emailPreferences', preserveScroll: true });
};
</script>

<template>
    <FormSection id="email-preferences" @submitted="save">
        <template #title>
            Email
        </template>

        <template #description>
            Choose which emails Dot.Press sends you. All of these still appear under the bell at the top of the page.
        </template>

        <template #form>
            <fieldset class="ac-prefs">
                <legend class="pr-sr">Emails to send me</legend>
                <div v-for="choice in choices" :key="choice.key" class="ac-pref">
                    <label class="pr-check" :for="`email-pref-${choice.key}`">
                        <Checkbox :id="`email-pref-${choice.key}`" v-model:checked="form[choice.key]" :name="choice.key" :aria-describedby="`email-pref-${choice.key}-hint`" />
                        <span>{{ choice.label }}</span>
                    </label>
                    <p :id="`email-pref-${choice.key}-hint`" class="ac-pref__hint">{{ choice.hint }}</p>
                    <InputError :message="form.errors[choice.key]" />
                </div>
            </fieldset>
            <p class="ac-text ac-pref__fixed">
                Sign-in codes, password resets and team invitations are always sent: they keep your account safe.
            </p>
        </template>

        <template #actions>
            <ActionMessage :on="form.recentlySuccessful">
                Saved.
            </ActionMessage>

            <PrimaryButton :disabled="form.processing">
                Save
            </PrimaryButton>
        </template>
    </FormSection>
</template>
