<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    pending: { type: Array, default: () => [] },
    reviewed: { type: Array, default: () => [] },
});

const rejectingId = ref(null);
const copiedId = ref(null);

// Approving only records the decision. Nothing runs on the server: the
// operator applies the update on a branch and CI plus the deploy ship it.
async function copyCommand(proposal) {
    try {
        await navigator.clipboard.writeText(proposal.proposed_command);
        copiedId.value = proposal.id;
        setTimeout(() => { if (copiedId.value === proposal.id) copiedId.value = null; }, 2000);
    } catch {
        copiedId.value = null;
    }
}
const rejectForm = useForm({ reason: '' });

function approve(proposal) {
    useForm({}).post(`/operator/dependency-patches/${proposal.id}/approve`);
}

function promptReject(proposal) {
    rejectingId.value = proposal.id;
    rejectForm.reason = '';
}

function cancelReject() {
    rejectingId.value = null;
}

function confirmReject(proposal) {
    rejectForm.post(`/operator/dependency-patches/${proposal.id}/reject`, {
        onSuccess: () => { rejectingId.value = null; },
    });
}
</script>

<template>
    <AppLayout title="Dependency patches">
        <h2 class="ac-h2">Waiting for a decision <span class="pr-state">{{ pending.length }}</span></h2>

        <div v-if="pending.length" class="ac-op">
            <div v-for="proposal in pending" :key="proposal.id" class="ac-op-item">
                <p class="ac-op-t">{{ proposal.manager }}: {{ proposal.risk_summary }}</p>
                <p class="ac-op-s">Proposed command <code>{{ proposal.proposed_command }}</code></p>
                <p class="ac-op-s">Approving records your decision. Nothing runs on this server.</p>
                <ul class="ac-op-adv">
                    <li v-for="(advisory, i) in proposal.advisories" :key="i">
                        {{ advisory.package }} ({{ advisory.severity }}): {{ advisory.title }}
                    </li>
                </ul>

                <div v-if="rejectingId === proposal.id" class="ac-op-do">
                    <label class="pr-sr" :for="`reject-${proposal.id}`">Reason for rejecting</label>
                    <input :id="`reject-${proposal.id}`" v-model="rejectForm.reason" type="text" placeholder="Reason for rejecting" class="pr-field">
                    <button type="button" class="pr-btn pr-btn--danger-solid" @click="confirmReject(proposal)">Reject it</button>
                    <button type="button" class="pr-btn" @click="cancelReject">Cancel</button>
                </div>
                <div v-else class="ac-op-do">
                    <button type="button" class="pr-btn pr-btn--primary" @click="approve(proposal)">Approve</button>
                    <button type="button" class="pr-btn pr-btn--danger-quiet" @click="promptReject(proposal)">Reject</button>
                </div>
            </div>
        </div>
        <p v-else class="ac-empty">Nothing waiting for a decision.</p>

        <h2 class="ac-h2">Recently decided</h2>

        <div v-if="reviewed.length" class="ac-op">
            <div v-for="proposal in reviewed" :key="proposal.id" class="ac-op-item">
                <div style="display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px 16px; align-items: center;">
                    <span>{{ proposal.manager }}: {{ proposal.risk_summary }}</span>
                    <span class="ac-state">
                        <span
                            class="pr-bead pr-bead--sm"
                            :class="{ 'pr-bead--warn': proposal.status === 'rejected' || proposal.status === 'failed' }"
                            :data-state="proposal.status === 'applied' ? 'solid' : proposal.status === 'approved' ? 'current' : undefined"
                            aria-hidden="true"
                        />
                        {{ proposal.status }}
                    </span>
                </div>
                <template v-if="proposal.status === 'approved'">
                    <p class="ac-op-s">
                        Next step: apply this update on a branch with the command below, open a pull request,
                        and CI and the deploy pipeline ship it.
                    </p>
                    <div class="ac-op-do">
                        <p class="ac-op-s" style="margin-top: 0;"><code style="user-select: all;">{{ proposal.proposed_command }}</code></p>
                        <button type="button" class="pr-btn" @click="copyCommand(proposal)">
                            {{ copiedId === proposal.id ? 'Copied' : 'Copy command' }}
                        </button>
                        <span class="pr-sr" aria-live="polite">{{ copiedId === proposal.id ? 'Command copied' : '' }}</span>
                    </div>
                </template>
            </div>
        </div>
        <p v-else class="ac-empty">Nothing decided yet.</p>
    </AppLayout>
</template>
