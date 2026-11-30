<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

defineProps<{
    start: string;
    end: string;
    usageAvailable: boolean;
    days: { date: string; generations: number; charged: string; cost: string; profit: string; pixelforge_cost: string | null; matches: boolean | null }[];
    perUser: { date: string; user: string; generations: number; charged: string; cost: string; profit: string }[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Operator report', href: '/admin/report' }];
</script>

<template>
    <Head title="Operator report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-6 p-4">
            <div>
                <h2 class="text-lg font-semibold">Spend, provider cost and profit</h2>
                <p class="text-sm text-muted-foreground">
                    {{ start }} to {{ end }}, by the UTC day a generation completed (the same rule Pixelforge's usage report uses). Provider
                    cost is shown exactly, to nine decimals, next to Pixelforge's own figure for this API key.
                </p>
                <p v-if="!usageAvailable" class="text-sm text-red-600">Couldn't load Pixelforge's usage report right now.</p>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left">
                        <tr>
                            <th class="p-2">Day (UTC)</th>
                            <th class="p-2 text-right">Images</th>
                            <th class="p-2 text-right">Charged to users</th>
                            <th class="p-2 text-right">Provider cost (ours)</th>
                            <th class="p-2 text-right">Provider cost (Pixelforge)</th>
                            <th class="p-2 text-right">Profit</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="d in days" :key="d.date" class="border-t">
                            <td class="p-2">{{ d.date }}</td>
                            <td class="p-2 text-right">{{ d.generations }}</td>
                            <td class="p-2 text-right">{{ d.charged }}</td>
                            <td class="p-2 text-right font-mono">${{ d.cost }}</td>
                            <td class="p-2 text-right font-mono">
                                <template v-if="d.pixelforge_cost !== null">
                                    ${{ d.pixelforge_cost }}
                                    <span :class="d.matches ? 'text-green-600' : 'text-red-600'">{{ d.matches ? '✓' : '✗' }}</span>
                                </template>
                                <span v-else class="text-muted-foreground">–</span>
                            </td>
                            <td class="p-2 text-right">{{ d.profit }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div>
                <h3 class="mb-2 font-semibold">By day and user</h3>
                <p v-if="!perUser.length" class="text-sm text-muted-foreground">No completed generations in this range.</p>
                <div v-else class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-left">
                            <tr>
                                <th class="p-2">Day (UTC)</th>
                                <th class="p-2">User</th>
                                <th class="p-2 text-right">Images</th>
                                <th class="p-2 text-right">Charged</th>
                                <th class="p-2 text-right">Provider cost</th>
                                <th class="p-2 text-right">Profit</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in perUser" :key="r.date + r.user" class="border-t">
                                <td class="p-2">{{ r.date }}</td>
                                <td class="p-2">{{ r.user }}</td>
                                <td class="p-2 text-right">{{ r.generations }}</td>
                                <td class="p-2 text-right">{{ r.charged }}</td>
                                <td class="p-2 text-right font-mono">${{ r.cost }}</td>
                                <td class="p-2 text-right">{{ r.profit }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
