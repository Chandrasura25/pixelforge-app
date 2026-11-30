<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { estimate, type Pricing } from '@/lib/pricing';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

interface Generation {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
    status: 'submitting' | 'queued' | 'processing' | 'succeeded' | 'failed';
    estimate: string;
    charge: string | null;
    charge_exact: string | null;
    image_url: string | null;
    image_expired: boolean;
    error: string | null;
    created_at: string;
}

const props = defineProps<{
    pricing: Pricing;
    markupBps: number;
    sizes: string[];
    qualities: string[];
    generations: Generation[];
}>();

const page = usePage<SharedData & { balance: string | null; flash: { error?: string } }>();
const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: '/generations' }];

const form = useForm({ prompt: '', size: '1024x1024', quality: 'medium', reference_images: [] as string[] });

const references = computed(() => form.reference_images.filter((u) => u.trim() !== ''));
const price = computed(() => estimate(props.pricing, props.markupBps, form.prompt, form.size, form.quality, references.value.length));

function addReference() {
    if (form.reference_images.length < 4) form.reference_images.push('');
}

function submit() {
    form.transform((d) => ({ ...d, reference_images: references.value })).post('/generations', {
        preserveScroll: true,
        onSuccess: () => form.reset('prompt', 'reference_images'),
    });
}

function buy(amount: string) {
    router.post('/credits', { amount }, { preserveScroll: true });
}

// Live status: re-fetch the list every 2s while anything is still in flight.
const inFlight = computed(() => props.generations.some((g) => !['succeeded', 'failed'].includes(g.status)));
const { start, stop } = usePoll(2000, { only: ['generations', 'balance'] }, { autoStart: false });
watch(inFlight, (busy) => (busy ? start() : stop()), { immediate: true });

const statusLabel: Record<Generation['status'], string> = {
    submitting: 'Sending…',
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Done',
    failed: 'Failed',
};
const statusClass: Record<Generation['status'], string> = {
    submitting: 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300',
    queued: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    processing: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    succeeded: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    failed: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
};
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4 lg:grid-cols-[minmax(0,420px)_1fr]">
            <!-- Generate -->
            <form class="space-y-4 rounded-xl border p-4" @submit.prevent="submit">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-semibold">New image</h2>
                    <div class="text-right text-sm">
                        <div class="text-muted-foreground">Balance</div>
                        <div class="font-semibold">{{ page.props.balance }}</div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-muted-foreground">Buy credits:</span>
                    <Button v-for="a in ['1.00', '5.00', '20.00']" :key="a" type="button" variant="outline" size="sm" @click="buy(a)">+${{ a }}</Button>
                </div>

                <div class="space-y-1.5">
                    <Label for="prompt">Prompt</Label>
                    <textarea
                        id="prompt"
                        v-model="form.prompt"
                        rows="4"
                        maxlength="4000"
                        required
                        class="w-full rounded-md border bg-transparent px-3 py-2 text-sm"
                        placeholder="A lighthouse on a cliff at dawn, oil painting"
                    />
                    <p class="text-xs text-muted-foreground">Tip: [fail], [slow] or [duplicate] in the prompt trigger Pixelforge's test behaviours.</p>
                    <p v-if="form.errors.prompt" class="text-sm text-red-600">{{ form.errors.prompt }}</p>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="space-y-1.5">
                        <Label for="size">Size</Label>
                        <select id="size" v-model="form.size" class="w-full rounded-md border bg-transparent px-3 py-2 text-sm">
                            <option v-for="s in sizes" :key="s" :value="s">{{ s }}</option>
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <Label for="quality">Quality</Label>
                        <select id="quality" v-model="form.quality" class="w-full rounded-md border bg-transparent px-3 py-2 text-sm">
                            <option v-for="q in qualities" :key="q" :value="q">{{ q }}</option>
                        </select>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <Label>Reference images (optional, up to 4)</Label>
                    <div v-for="(_, i) in form.reference_images" :key="i" class="flex gap-2">
                        <Input v-model="form.reference_images[i]" type="url" placeholder="https://…/style.png" />
                        <Button type="button" variant="ghost" size="sm" @click="form.reference_images.splice(i, 1)">✕</Button>
                    </div>
                    <Button v-if="form.reference_images.length < 4" type="button" variant="outline" size="sm" @click="addReference">+ Add image URL</Button>
                    <p v-for="(msg, key) in form.errors" :key="key" class="text-sm text-red-600">
                        <template v-if="String(key).startsWith('reference_images')">{{ msg }}</template>
                    </p>
                </div>

                <div class="rounded-lg bg-muted p-3 text-sm">
                    <div class="flex justify-between">
                        <span>Estimated price</span>
                        <span class="font-semibold">{{ price.min }} – {{ price.max }}</span>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground">
                        The exact price depends on how many tokens the model uses and is only known when the image is ready. We reserve the
                        maximum from your balance and charge the exact amount when it finishes. Failed images are free.
                    </p>
                </div>

                <p v-if="page.props.flash?.error" class="text-sm text-red-600">{{ page.props.flash.error }}</p>

                <Button type="submit" class="w-full" :disabled="form.processing || !form.prompt.trim()">Generate · up to {{ price.max }}</Button>
            </form>

            <!-- History -->
            <section class="space-y-3">
                <h2 class="text-lg font-semibold">Your images</h2>
                <p v-if="!generations.length" class="text-sm text-muted-foreground">Nothing yet. Your generations will show up here.</p>

                <article v-for="g in generations" :key="g.id" class="flex gap-4 rounded-xl border p-3">
                    <div class="flex h-28 w-28 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted text-xs text-muted-foreground">
                        <img v-if="g.image_url && !g.image_expired" :src="g.image_url" :alt="g.prompt" class="h-full w-full object-cover" />
                        <span v-else-if="g.status === 'succeeded'">Image link expired</span>
                        <span v-else-if="g.status === 'failed'">No image</span>
                        <span v-else class="animate-pulse">Working…</span>
                    </div>
                    <div class="min-w-0 flex-1 space-y-1 text-sm">
                        <div class="flex items-center gap-2">
                            <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusClass[g.status]">{{ statusLabel[g.status] }}</span>
                            <span class="text-xs text-muted-foreground">{{ g.size }} · {{ g.quality }} · {{ new Date(g.created_at).toLocaleString() }}</span>
                        </div>
                        <p class="line-clamp-2">{{ g.prompt }}</p>
                        <p class="text-xs text-muted-foreground">
                            Estimated {{ g.estimate }}
                            <template v-if="g.charge">
                                · <span class="font-medium text-foreground" :title="`Exactly $${g.charge_exact}`">Charged {{ g.charge }}</span>
                            </template>
                            <template v-else-if="g.status === 'failed'"> · Not charged</template>
                        </p>
                        <p v-if="g.error" class="text-xs text-red-600">{{ g.error }}</p>
                    </div>
                </article>
            </section>
        </div>
    </AppLayout>
</template>
