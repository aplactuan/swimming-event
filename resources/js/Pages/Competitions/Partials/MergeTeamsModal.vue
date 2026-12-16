<script setup lang="ts">
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import type { Competition, Team } from '@/types';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    competition: Competition;
    teams: Team[];
}>();

const show = ref(false);
const keepMode = ref<'existing' | 'new'>('existing');

const form = useForm({
    team_ids: [] as string[],
    target_team_id: '',
    name: '',
});

const selectedTeams = computed(() =>
    props.teams.filter((team) => form.team_ids.includes(team.id)),
);

const canSubmit = computed(
    () =>
        selectedTeams.value.length >= 2 &&
        (keepMode.value === 'existing'
            ? form.target_team_id !== ''
            : form.name.trim() !== ''),
);

const mergedSwimmerCount = computed(() =>
    selectedTeams.value.reduce(
        (total, team) => total + (team.participants_count ?? 0),
        0,
    ),
);

const resultName = computed(() =>
    keepMode.value === 'existing'
        ? (selectedTeams.value.find((team) => team.id === form.target_team_id)
              ?.name ?? '')
        : form.name.trim(),
);

watch(
    () => form.team_ids.slice(),
    (teamIds) => {
        if (! teamIds.includes(form.target_team_id)) {
            form.target_team_id = teamIds[0] ?? '';
        }
    },
);

const isSelected = (team: Team) => form.team_ids.includes(team.id);

const toggleTeam = (team: Team, checked: boolean) => {
    form.team_ids = checked
        ? [...form.team_ids, team.id]
        : form.team_ids.filter((id) => id !== team.id);
};

const swimmerCountLabel = (team: Team) => {
    const count = team.participants_count ?? 0;

    return `${count} ${count === 1 ? 'swimmer' : 'swimmers'}`;
};

const open = () => {
    form.reset();
    form.clearErrors();
    keepMode.value = 'existing';
    show.value = true;
};

const close = () => {
    show.value = false;
    form.reset();
    form.clearErrors();
};

const submit = () => {
    form
        .transform((data) => ({
            team_ids: data.team_ids,
            target_team_id:
                keepMode.value === 'existing' ? data.target_team_id : null,
            name: keepMode.value === 'new' ? data.name : null,
        }))
        .post(route('teams.merge', { competition: props.competition.id }), {
            preserveScroll: true,
            onSuccess: () => close(),
        });
};

defineExpose({ open });
</script>

<template>
    <Modal :show="show" max-width="lg" @close="close">
        <form class="p-6" @submit.prevent="submit">
            <div class="sm-label">Combine squads</div>
            <h2 class="mt-1 text-2xl font-bold text-ink">Merge teams</h2>
            <p class="mt-1 text-sm text-ink-muted">
                Swimmers, relay entries and heat lanes from the selected teams
                move to one team. The other teams are removed.
            </p>

            <fieldset class="mt-6">
                <legend class="text-sm font-medium text-ink">
                    Teams to merge
                </legend>
                <ul
                    class="mt-2 max-h-64 space-y-1 overflow-y-auto rounded-xl border border-surface-muted p-2"
                >
                    <li v-for="team in teams" :key="team.id">
                        <label
                            class="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface"
                        >
                            <Checkbox
                                :checked="isSelected(team)"
                                @update:checked="toggleTeam(team, $event)"
                            />
                            <span class="flex-1 text-sm text-ink">
                                {{ team.name }}
                            </span>
                            <span
                                v-if="team.participants_count !== undefined"
                                class="text-xs text-ink-muted"
                            >
                                {{ swimmerCountLabel(team) }}
                            </span>
                        </label>
                    </li>
                </ul>
                <InputError class="mt-2" :message="form.errors.team_ids" />
            </fieldset>

            <fieldset v-if="selectedTeams.length >= 2" class="mt-6">
                <legend class="text-sm font-medium text-ink">Merge into</legend>

                <div class="mt-2 space-y-2">
                    <label class="flex items-center gap-2 text-sm text-ink">
                        <input
                            v-model="keepMode"
                            type="radio"
                            value="existing"
                            class="border-surface-muted text-pool focus:ring-pool/20"
                        />
                        One of the selected teams
                    </label>

                    <div v-if="keepMode === 'existing'" class="ml-6 space-y-1">
                        <label
                            v-for="team in selectedTeams"
                            :key="team.id"
                            class="flex items-center gap-2 text-sm text-ink"
                        >
                            <input
                                v-model="form.target_team_id"
                                type="radio"
                                :value="team.id"
                                class="border-surface-muted text-pool focus:ring-pool/20"
                            />
                            {{ team.name }}
                        </label>
                        <InputError
                            class="mt-2"
                            :message="form.errors.target_team_id"
                        />
                    </div>

                    <label class="flex items-center gap-2 text-sm text-ink">
                        <input
                            v-model="keepMode"
                            type="radio"
                            value="new"
                            class="border-surface-muted text-pool focus:ring-pool/20"
                        />
                        A new team
                    </label>

                    <div v-if="keepMode === 'new'" class="ml-6">
                        <InputLabel for="merged_team_name" value="New team name" />
                        <TextInput
                            id="merged_team_name"
                            v-model="form.name"
                            type="text"
                            class="mt-1 block w-full"
                            autocomplete="off"
                        />
                        <InputError class="mt-2" :message="form.errors.name" />
                    </div>
                </div>

                <p
                    v-if="resultName !== ''"
                    class="mt-4 rounded-xl bg-surface px-4 py-3 text-sm text-ink-muted"
                >
                    {{ selectedTeams.length }} teams and
                    {{ mergedSwimmerCount }}
                    {{ mergedSwimmerCount === 1 ? 'swimmer' : 'swimmers' }}
                    will become
                    <span class="font-semibold text-ink">{{ resultName }}</span>.
                </p>
            </fieldset>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="close">
                    Cancel
                </SecondaryButton>
                <PrimaryButton
                    :class="{ 'opacity-25': form.processing || ! canSubmit }"
                    :disabled="form.processing || ! canSubmit"
                >
                    Merge teams
                </PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
