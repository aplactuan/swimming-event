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

const form = useForm({
    first_name: '',
    last_name: '',
    birthdate: '',
    gender: '' as ParticipantGender | '',
    classification_id: '',
    has_team: true,
    team_name: '',
    event_ids: [] as string[],
});

const hasSwimmerDetails = computed(
    () => form.birthdate !== '' && form.gender !== '' && form.classification_id !== '',
);

const isBirthdateInRange = (eligibility: RegistrationEventEligibility) => {
    const { start_birthday: start, end_birthday: end } = eligibility;

    if (start === null && end === null) {
        return false;
    }

    return (start === null || form.birthdate >= start)
        && (end === null || form.birthdate <= end);
};

const eligibleEvents = computed(() => {
    if (! hasSwimmerDetails.value) {
        return [];
    }

    return props.events.filter(
        (event) => (event.gender === 'mixed' || event.gender === form.gender)
            && event.eligibilities.some(
                (eligibility) => eligibility.classification_id === form.classification_id
                    && isBirthdateInRange(eligibility),
            ),
    );
});

watch(eligibleEvents, (events) => {
    const eligibleIds = new Set(events.map((event) => event.id));

    form.event_ids = form.event_ids.filter((id) => eligibleIds.has(id));
});

const eventErrors = computed(() =>
    Object.entries(form.errors)
        .filter(([key]) => key === 'event_ids' || key.startsWith('event_ids.'))
        .map(([, message]) => message),
);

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
    form.post(route('public-registration.store', props.competition.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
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
                Registration received. You can register another swimmer below.
            </div>

            <form class="sm-card space-y-8" @submit.prevent="submit">
                <section class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <InputLabel for="first_name" value="First name" />
                        <TextInput
                            id="first_name"
                            v-model="form.first_name"
                            type="text"
                            class="mt-1 block w-full"
                            required
                            autocomplete="given-name"
                        />
                        <InputError class="mt-2" :message="form.errors.first_name" />
                    </div>

                    <div>
                        <InputLabel for="last_name" value="Last name" />
                        <TextInput
                            id="last_name"
                            v-model="form.last_name"
                            type="text"
                            class="mt-1 block w-full"
                            required
                            autocomplete="family-name"
                        />
                        <InputError class="mt-2" :message="form.errors.last_name" />
                    </div>

                    <div>
                        <InputLabel for="birthdate" value="Birthday" />
                        <TextInput
                            id="birthdate"
                            v-model="form.birthdate"
                            type="date"
                            class="mt-1 block w-full"
                            required
                        />
                        <InputError class="mt-2" :message="form.errors.birthdate" />
                    </div>

                    <div>
                        <InputLabel for="gender" value="Gender" />
                        <select
                            id="gender"
                            v-model="form.gender"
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
                        <InputError class="mt-2" :message="form.errors.gender" />
                    </div>

                    <div class="sm:col-span-2">
                        <InputLabel for="classification_id" value="Classification" />
                        <select
                            id="classification_id"
                            v-model="form.classification_id"
                            class="sm-input mt-1 block w-full"
                            required
                        >
                            <option disabled value="">Select classification</option>
                            <option
                                v-for="classification in classifications"
                                :key="classification.id"
                                :value="classification.id"
                            >
                                {{ classification.label }}
                            </option>
                        </select>
                        <InputError class="mt-2" :message="form.errors.classification_id" />
                    </div>
                </section>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-medium text-ink">Does the swimmer have a team?</legend>
                    <div class="flex gap-6">
                        <label class="flex items-center gap-2 text-sm text-ink">
                            <input
                                v-model="form.has_team"
                                type="radio"
                                name="has_team"
                                :value="true"
                                class="border-surface-muted text-ink focus:ring-ink/20"
                            >
                            Yes
                        </label>
                        <label class="flex items-center gap-2 text-sm text-ink">
                            <input
                                v-model="form.has_team"
                                type="radio"
                                name="has_team"
                                :value="false"
                                class="border-surface-muted text-ink focus:ring-ink/20"
                            >
                            No
                        </label>
                    </div>

                    <div v-if="form.has_team" class="max-w-md">
                        <InputLabel for="team_name" value="Team name" />
                        <TextInput
                            id="team_name"
                            v-model="form.team_name"
                            type="text"
                            class="mt-1 block w-full"
                            required
                            autocomplete="organization"
                        />
                    </div>
                    <p v-else class="text-sm text-ink-muted">
                        The swimmer will be entered as <span class="font-medium text-ink">Unattached</span>.
                    </p>
                    <InputError :message="form.errors.team_name" />
                    <InputError :message="form.errors.has_team" />
                </fieldset>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-medium text-ink">Events</legend>
                    <p v-if="events.length === 0" class="text-sm text-ink-muted">
                        No events have been set up for this competition yet.
                    </p>
                    <p v-else-if="! hasSwimmerDetails" class="text-sm text-ink-muted">
                        Enter the swimmer's birthday, gender, and classification to see the events they can join.
                    </p>
                    <p v-else-if="eligibleEvents.length === 0" class="text-sm text-ink-muted">
                        No events are open to this swimmer's classification, age, and gender.
                    </p>
                    <div v-else class="grid gap-2 sm:grid-cols-2">
                        <label
                            v-for="event in eligibleEvents"
                            :key="event.id"
                            class="flex items-center gap-3 rounded-lg border border-surface-muted px-3 py-2 text-sm text-ink hover:border-aqua-deep/40"
                        >
                            <input
                                v-model="form.event_ids"
                                type="checkbox"
                                :value="event.id"
                                class="rounded border-surface-muted text-ink focus:ring-ink/20"
                            >
                            <span class="flex-1">{{ event.name }}</span>
                            <span class="text-xs text-ink-muted">{{ genderLabel[event.gender] }}</span>
                        </label>
                    </div>
                    <InputError
                        v-for="message in eventErrors"
                        :key="message"
                        :message="message"
                    />
                </fieldset>

                <div class="flex justify-end">
                    <PrimaryButton
                        :class="{ 'opacity-25': form.processing }"
                        :disabled="form.processing"
                    >
                        Register swimmer
                    </PrimaryButton>
                </div>
            </form>
        </div>
    </PublicLayout>
</template>
