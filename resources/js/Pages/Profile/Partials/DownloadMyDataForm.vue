<script setup>
import ActionSection from '@/Components/ActionSection.vue';
</script>

<template>
    <ActionSection>
        <template #title>
            Your data
        </template>

        <template #description>
            A copy of what Dot.Press holds about you.
        </template>

        <template #content>
            <p class="ac-text">
                One JSON file with your profile, your teams, the titles of decks you own, your comments, your reviews, your export history and your AI requests. Slide content is not in it: export each deck as PowerPoint or PDF for that.
            </p>

            <div class="ac-actions">
                <a :href="route('profile.my-data')" class="pr-btn" download>
                    Download my data
                </a>
            </div>
        </template>
    </ActionSection>
</template>
