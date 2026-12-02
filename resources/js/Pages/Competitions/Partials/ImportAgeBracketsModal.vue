<script setup lang="ts">
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import type { Classification, Competition } from '@/types';
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';

const props = defineProps<{
    competition: Competition;
    classifications: Classification[];
}>();

const show = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);

const form = useForm<{
    file: File | null;
    classification_ids: string[];
}>({
    file: null,
    classification_ids: [],
});

type TargetOption = {
    id: string;
    label: string;
};

const targetOptions = computed((): TargetOption[] => {
    const options: TargetOption[] = [];

    for (const root of props.classifications) {
        options.push({ id: root.id, label: root.name });

        for (const child of root.children ?? []) {
            options.push({ id: child.id, label: `${root.name} / ${child.name}` });
        }
    }

    return options;
});

const toggleTarget = (classificationId: string) => {
    if (form.classification_ids.includes(classificationId)) {
        form.classification_ids = form.classification_ids.filter(
            (id) => id !== classificationId,
        );

        return;
    }

    form.classification_ids = [...form.classification_ids, classificationId];
};

const resetFileInput = () => {
    if (fileInput.value) {
        fileInput.value.value = '';
    }
};

const open = () => {
    form.clearErrors();
    form.reset();
    show.value = true;

    nextTick(resetFileInput);
};

const close = () => {
    show.value = false;
    form.clearErrors();
    form.reset();
    resetFileInput();
};

const submit = () => {
    form.post(
        route('age-brackets.import', {
            competition: props.competition.id,
        }),
        {
            preserveScroll: true,
            onSuccess: () => close(),
        },
    );
};

const onFileChange = (event: Event) => {
    const input = event.target as HTMLInputElement;
    form.file = input.files?.[0] ?? null;
};

defineExpose({ open });
</script>

<template>
    <Modal :show="show" max-width="lg" @close="close">
        <form class="p-6" @submit.prevent="submit">
            <div class="sm-label">Bulk import</div>
            <h2 class="mt-1 text-2xl font-bold text-ink">
                Import age brackets
            </h2>
            <p class="mt-1 text-sm text-ink-muted">
                Upload a CSV (max 2 MB) with Name, Start Birthday, and End Birthday
                (YYYY-MM-DD or MM/DD/YYYY). Leave one birthday blank for open-ended brackets
                like "5 &amp; under". Brackets whose name already exists in a classification are skipped.
            </p>

            <div class="mt-6">
                <InputLabel for="age_bracket_import_file" value="CSV file" />
                <input
                    id="age_bracket_import_file"
                    ref="fileInput"
                    type="file"
                    accept=".csv,text/csv,text/plain"
                    class="sm-input mt-1 block w-full"
                    required
                    @change="onFileChange"
                >
                <InputError class="mt-2" :message="form.errors.file" />
            </div>

            <div class="mt-6">
                <div class="sm-label">Import into</div>
                <div
                    v-if="targetOptions.length === 0"
                    class="mt-2 rounded-xl bg-surface px-4 py-6 text-sm text-ink-muted"
                >
                    Add a classification first.
                </div>
                <ul v-else class="mt-2 max-h-64 space-y-2 overflow-y-auto">
                    <li
                        v-for="option in targetOptions"
                        :key="option.id"
                    >
                        <label
                            class="flex cursor-pointer items-center gap-3 rounded-xl border border-surface-muted px-3 py-2.5 hover:border-pool/60"
                        >
                            <input
                                type="checkbox"
                                class="rounded border-surface-muted text-pool focus:ring-pool"
                                :checked="form.classification_ids.includes(option.id)"
                                @change="toggleTarget(option.id)"
                            >
                            <span class="text-sm font-medium text-ink">
                                {{ option.label }}
                            </span>
                        </label>
                    </li>
                </ul>
                <InputError class="mt-2" :message="form.errors.classification_ids" />
                <InputError class="mt-2" :message="form.errors['classification_ids.0']" />
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="close">
                    Cancel
                </SecondaryButton>
                <PrimaryButton
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing || form.classification_ids.length === 0"
                >
                    Import
                </PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
