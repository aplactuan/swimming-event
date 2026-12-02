<script setup lang="ts">
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import PublicLayout from '@/Layouts/PublicLayout.vue';
import { EventGender, ParticipantGender } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

type RegistrationCompetition = {
    id: string;
    name: string;
    venue: string;
    competition_date: string;
    registration_deadline: string;
};

type RegistrationEventEligibility = {
    classification_id: string;
    start_birthday: string | null;
    end_birthday: string | null;
};

type RegistrationEvent = {
    id: string;
    name: string;
    gender: EventGender;
    eligibilities: RegistrationEventEligibility[];
};

type RegistrationType = 'individual' | 'team';

type SwimmerEntry = {
    key: number;
    first_name: string;
    last_name: string;
    birthdate: string;
    gender: ParticipantGender | '';
    classification_id: string;
    event_ids: string[];
};

const props = defineProps<{
    competition: RegistrationCompetition;
    classifications: { id: string; label: string }[];
    events: RegistrationEvent[];
    genders: { value: ParticipantGender; label: string }[];
}>();

const page = usePage();
const submitted = computed(
    () => page.props.flash.status === 'registration-submitted',
);

const defaultClassificationId = computed(() => props.classifications[0]?.id ?? '');

let nextSwimmerKey = 1;

const newSwimmer = (): SwimmerEntry => ({
    key: nextSwimmerKey++,
    first_name: '',
    last_name: '',
    birthdate: '',
    gender: '',
    classification_id: defaultClassificationId.value,
    event_ids: [],
});

const form = useForm({
    registration_type: '' as RegistrationType | '',
    team_name: '',
    swimmers: [newSwimmer()],
});

const isTeam = computed(() => form.registration_type === 'team');

const errors = computed(() => form.errors as Record<string, string | undefined>);

const swimmerError = (index: number, field: string) =>
    errors.value[`swimmers.${index}.${field}`];

const swimmerEventErrors = (index: number) =>
    Object.entries(errors.value)
        .filter(([key]) =>
            key === `swimmers.${index}.event_ids`
            || key.startsWith(`swimmers.${index}.event_ids.`))
        .map(([, message]) => message)
        .filter((message): message is string => message !== undefined);

const hasSwimmerDetails = (swimmer: SwimmerEntry) =>
    swimmer.birthdate !== '' && swimmer.gender !== '' && swimmer.classification_id !== '';

const isBirthdateInRange = (birthdate: string, eligibility: RegistrationEventEligibility) => {
    const { start_birthday: start, end_birthday: end } = eligibility;

    if (start === null && end === null) {
        return false;
    }

    return (start === null || birthdate >= start)
        && (end === null || birthdate <= end);
};

const eligibleEventsFor = (swimmer: SwimmerEntry): RegistrationEvent[] => {
    if (! hasSwimmerDetails(swimmer)) {
        return [];
    }

    return props.events.filter(
        (event) => (event.gender === 'mixed' || event.gender === swimmer.gender)
            && event.eligibilities.some(
                (eligibility) => eligibility.classification_id === swimmer.classification_id
                    && isBirthdateInRange(swimmer.birthdate, eligibility),
            ),
    );
};

/**
 * Keep each swimmer's ticked events in step with what they qualify for: drop events
 * that stop matching and tick events that newly match, so every eligible event starts
 * checked while an event the user unticked stays unticked.
 */
watch(
    () => new Map(
        form.swimmers.map((swimmer) => [
            swimmer.key,
            eligibleEventsFor(swimmer).map((event) => event.id),
        ]),
    ),
    (eligibleBySwimmer, previousEligibleBySwimmer) => {
        form.swimmers.forEach((swimmer) => {
            const eligibleIds = eligibleBySwimmer.get(swimmer.key) ?? [];
            const previousIds = new Set(previousEligibleBySwimmer?.get(swimmer.key) ?? []);
            const eligibleIdSet = new Set(eligibleIds);

            const keptIds = swimmer.event_ids.filter((id) => eligibleIdSet.has(id));
            const newlyEligibleIds = eligibleIds.filter(
                (id) => ! previousIds.has(id) && ! keptIds.includes(id),
            );

            if (keptIds.length !== swimmer.event_ids.length || newlyEligibleIds.length > 0) {
                swimmer.event_ids = [...keptIds, ...newlyEligibleIds];
            }
        });
    },
    { immediate: true },
);

watch(
    () => form.registration_type,
    (type) => {
        if (type === 'individual' && form.swimmers.length > 1) {
            form.swimmers = form.swimmers.slice(0, 1);
        }
    },
);

const addSwimmer = () => {
    form.swimmers.push(newSwimmer());
};

const removeSwimmer = (index: number) => {
    form.swimmers.splice(index, 1);
    form.clearErrors();
};

const genderLabel: Record<EventGender, string> = {
    male: 'Male',
    female: 'Female',
    mixed: 'Mixed',
};

const formatDate = (value: string) =>
    new Intl.DateTimeFormat('en-US', {
        month: 'long',
        day: 'numeric',
        year: 'numeric',
    }).format(new Date(`${value}T00:00:00`));

const submit = () => {
    form
        .transform((data) => ({
            registration_type: data.registration_type,
            team_name: isTeam.value ? data.team_name : null,
            swimmers: data.swimmers.map(({ key: _key, ...swimmer }) => swimmer),
        }))
        .post(route('public-registration.store', props.competition.id), {
            preserveScroll: true,
            onSuccess: () => {
                form.team_name = '';
                form.swimmers = [newSwimmer()];
            },
        });
};
</script>

<template>
    <Head :title="`Register · ${competition.name}`" />

    <PublicLayout>
        <div class="space-y-8">
            <div class="border-b border-surface-muted pb-7">
                <Link :href="route('home')" class="text-sm font-medium text-pool-muted hover:text-ink">
                    &larr; All competitions
                </Link>
                <div class="sm-label mt-4">Swimmer registration</div>
                <h1 class="sm-heading mt-2">{{ competition.name }}</h1>
                <p class="mt-2 text-sm leading-6 text-ink-muted">
                    {{ competition.venue }} · {{ formatDate(competition.competition_date) }}
                    · Registration closes {{ formatDate(competition.registration_deadline) }}
                </p>
            </div>

            <div
                v-if="submitted"
                class="rounded-card border border-aqua-deep/30 bg-aqua/10 px-5 py-4 text-sm font-medium text-ink"
                role="status"
            >
                Registration received. You can register more swimmers below.
            </div>

            <form class="space-y-6" @submit.prevent="submit">
                <fieldset class="sm-card space-y-3">
                    <legend class="sr-only">Registration type</legend>
                    <div class="text-sm font-medium text-ink">Are you registering as an individual or as a team?</div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-lg border px-4 py-3 text-sm text-ink"
                            :class="form.registration_type === 'individual' ? 'border-aqua-deep' : 'border-surface-muted hover:border-aqua-deep/40'"
                        >
                            <input
                                v-model="form.registration_type"
                                type="radio"
                                name="registration_type"
                                value="individual"
                                class="mt-0.5 border-surface-muted text-ink focus:ring-ink/20"
                                required
                            >
                            <span>
                                <span class="block font-medium">Individual</span>
                                <span class="block text-ink-muted">One swimmer, entered as Unattached.</span>
                            </span>
                        </label>
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-lg border px-4 py-3 text-sm text-ink"
                            :class="form.registration_type === 'team' ? 'border-aqua-deep' : 'border-surface-muted hover:border-aqua-deep/40'"
                        >
                            <input
                                v-model="form.registration_type"
                                type="radio"
                                name="registration_type"
                                value="team"
                                class="mt-0.5 border-surface-muted text-ink focus:ring-ink/20"
                            >
                            <span>
                                <span class="block font-medium">Team</span>
                                <span class="block text-ink-muted">One or more swimmers from the same team.</span>
                            </span>
                        </label>
                    </div>
                    <InputError :message="form.errors.registration_type" />
                </fieldset>

                <template v-if="form.registration_type !== ''">
                    <div v-if="isTeam" class="sm-card">
                        <div class="max-w-md">
                            <InputLabel for="team_name" value="Team name" />
                            <TextInput
                                id="team_name"
                                v-model="form.team_name"
                                type="text"
                                class="mt-1 block w-full"
                                required
                                autocomplete="organization"
                            />
                            <InputError class="mt-2" :message="form.errors.team_name" />
                        </div>
                    </div>

                    <section
                        v-for="(swimmer, index) in form.swimmers"
                        :key="swimmer.key"
                        class="sm-card space-y-6"
                    >
                        <div v-if="isTeam" class="flex items-center justify-between">
                            <h2 class="text-base font-semibold text-ink">Swimmer {{ index + 1 }}</h2>
                            <button
                                v-if="form.swimmers.length > 1"
                                type="button"
                                class="text-sm font-semibold text-red-700 hover:text-red-800"
                                @click="removeSwimmer(index)"
                            >
                                Remove
                            </button>
                        </div>

                        <div class="grid gap-5 sm:grid-cols-2">
                            <div>
                                <InputLabel :for="`first_name_${swimmer.key}`" value="First name" />
                                <TextInput
                                    :id="`first_name_${swimmer.key}`"
                                    v-model="swimmer.first_name"
                                    type="text"
                                    class="mt-1 block w-full"
                                    required
                                    autocomplete="off"
                                />
                                <InputError class="mt-2" :message="swimmerError(index, 'first_name')" />
                            </div>

                            <div>
                                <InputLabel :for="`last_name_${swimmer.key}`" value="Last name" />
                                <TextInput
                                    :id="`last_name_${swimmer.key}`"
                                    v-model="swimmer.last_name"
                                    type="text"
                                    class="mt-1 block w-full"
                                    required
                                    autocomplete="off"
                                />
                                <InputError class="mt-2" :message="swimmerError(index, 'last_name')" />
                            </div>

                            <div>
                                <InputLabel :for="`birthdate_${swimmer.key}`" value="Birthday" />
                                <TextInput
                                    :id="`birthdate_${swimmer.key}`"
                                    v-model="swimmer.birthdate"
                                    type="date"
                                    class="mt-1 block w-full"
                                    required
                                />
                                <InputError class="mt-2" :message="swimmerError(index, 'birthdate')" />
                            </div>

                            <div>
                                <InputLabel :for="`gender_${swimmer.key}`" value="Gender" />
                                <select
                                    :id="`gender_${swimmer.key}`"
                                    v-model="swimmer.gender"
                                    class="sm-input mt-1 block w-full"
                                    required
                                >
                                    <option disabled value="">Select gender</option>
                                    <option
                                        v-for="gender in genders"
                                        :key="gender.value"
                                        :value="gender.value"
                                    >
                                        {{ gender.label }}
                                    </option>
                                </select>
                                <InputError class="mt-2" :message="swimmerError(index, 'gender')" />
                            </div>

                            <div class="sm:col-span-2">
                                <InputLabel :for="`classification_${swimmer.key}`" value="Classification" />
                                <select
                                    :id="`classification_${swimmer.key}`"
                                    v-model="swimmer.classification_id"
                                    class="sm-input mt-1 block w-full"
                                    required
                                >
                                    <option
                                        v-for="classification in classifications"
                                        :key="classification.id"
                                        :value="classification.id"
                                    >
                                        {{ classification.label }}
                                    </option>
                                </select>
                                <InputError class="mt-2" :message="swimmerError(index, 'classification_id')" />
                            </div>
                        </div>

                        <fieldset class="space-y-3">
                            <legend class="text-sm font-medium text-ink">Events</legend>
                            <p v-if="events.length === 0" class="text-sm text-ink-muted">
                                No events have been set up for this competition yet.
                            </p>
                            <p v-else-if="! hasSwimmerDetails(swimmer)" class="text-sm text-ink-muted">
                                Enter the swimmer's birthday, gender, and classification to see the events they can join.
                            </p>
                            <p v-else-if="eligibleEventsFor(swimmer).length === 0" class="text-sm text-ink-muted">
                                No events are open to this swimmer's classification, age, and gender.
                            </p>
                            <div v-else class="grid gap-2 sm:grid-cols-2">
                                <label
                                    v-for="event in eligibleEventsFor(swimmer)"
                                    :key="event.id"
                                    class="flex items-center gap-3 rounded-lg border border-surface-muted px-3 py-2 text-sm text-ink hover:border-aqua-deep/40"
                                >
                                    <input
                                        v-model="swimmer.event_ids"
                                        type="checkbox"
                                        :value="event.id"
                                        class="rounded border-surface-muted text-ink focus:ring-ink/20"
                                    >
                                    <span class="flex-1">{{ event.name }}</span>
                                    <span class="text-xs text-ink-muted">{{ genderLabel[event.gender] }}</span>
                                </label>
                            </div>
                            <InputError
                                v-for="message in swimmerEventErrors(index)"
                                :key="message"
                                :message="message"
                            />
                        </fieldset>
                    </section>

                    <InputError :message="form.errors.swimmers" />

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <button
                            v-if="isTeam"
                            type="button"
                            class="sm-btn-secondary"
                            @click="addSwimmer"
                        >
                            Add another swimmer
                        </button>
                        <span v-else />
                        <PrimaryButton
                            :class="{ 'opacity-25': form.processing }"
                            :disabled="form.processing"
                        >
                            {{ isTeam ? 'Register swimmers' : 'Register swimmer' }}
                        </PrimaryButton>
                    </div>
                </template>
            </form>
        </div>
    </PublicLayout>
</template>
