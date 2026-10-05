<script setup>
// Delivery dashboard: every endpoint of the organization with its success
// rate, latency and recent trouble, over the chosen window.
import { computed } from 'vue';
import { t } from '../i18n.js';
import { dateTime, fill, ms, number, percent, rateClass } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge, StatTile },
    Inertia: { Head, Link, router },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Webhooks+' },
    endpoints: { type: Array, default: () => [] },
    window: { type: Number, default: 24 },
    windows: { type: Array, default: () => [24, 168, 720] },
    hooksAvailable: { type: Boolean, default: true },
    can: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const totals = computed(() => {
    const sum = (key) => props.endpoints.reduce((n, e) => n + (e.deliveries[key] ?? 0), 0);
    const succeeded = sum('succeeded');
    const failed = sum('failed');
    return {
        total: sum('total'),
        failed,
        rate: succeeded + failed === 0 ? null : Math.round((succeeded / (succeeded + failed)) * 1000) / 10,
        paused: props.endpoints.filter((e) => !e.is_active).length,
    };
});

const windowLabel = (hours) => t(`window.h${hours}`);
const setWindow = (hours) => router.get(props.urls.self, { window: hours }, { preserveScroll: true, preserveState: true });
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="webhooks-plus-page">
            <PageHeader :title="t('dashboard.title')" :description="t('dashboard.description')">
                <template #actions>
                    <Button v-if="urls.coreWebhooks" as="Link" :href="urls.coreWebhooks" variant="secondary">{{ t('dashboard.manageWebhooks') }}</Button>
                    <Button v-if="urls.settings" as="Link" :href="urls.settings" variant="secondary">{{ t('dashboard.settings') }}</Button>
                </template>
            </PageHeader>

            <div v-if="!hooksAvailable" class="webhooks-plus-notice webhooks-plus-notice--warning" role="status">
                {{ t('common.hooksMissing') }}
            </div>

            <div class="webhooks-plus-toolbar" role="group" :aria-label="t('window.label')">
                <span class="webhooks-plus-muted">{{ t('window.label') }}</span>
                <div class="webhooks-plus-segmented">
                    <label v-for="hours in windows" :key="hours">
                        <input type="radio" name="window" :value="hours" :checked="hours === window" @change="setWindow(hours)" />
                        {{ windowLabel(hours) }}
                    </label>
                </div>
            </div>

            <div class="webhooks-plus-tiles">
                <StatTile :label="t('dashboard.deliveries')" :value="number(totals.total)" />
                <StatTile :label="t('dashboard.successRate')" :value="totals.rate === null ? '-' : percent(totals.rate)" />
                <StatTile :label="t('dashboard.failed')" :value="number(totals.failed)" />
                <StatTile :label="t('dashboard.paused')" :value="number(totals.paused)" />
            </div>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('dashboard.endpoints') }}</h2>
                <div v-if="endpoints.length === 0" class="webhooks-plus-empty">
                    {{ t('dashboard.empty') }}
                    <Link v-if="urls.coreWebhooks" :href="urls.coreWebhooks" class="webhooks-plus-link">{{ t('dashboard.createFirst') }}</Link>
                </div>
                <div v-else class="webhooks-plus-table-wrap">
                    <table class="webhooks-plus-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ t('dashboard.endpoint') }}</th>
                                <th scope="col">{{ t('dashboard.state') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.delivered') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.failed') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.pending') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.successRate') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.avgLatency') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('dashboard.p95Latency') }}</th>
                                <th scope="col">{{ t('dashboard.lastFailure') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="endpoint in endpoints" :key="endpoint.id">
                                <td>
                                    <Link :href="fill(urls.endpoint, endpoint.id)" class="webhooks-plus-link">{{ endpoint.name }}</Link>
                                    <div class="webhooks-plus-faint webhooks-plus-code">{{ endpoint.host }}</div>
                                </td>
                                <td>
                                    <Badge :variant="endpoint.is_active ? 'success' : 'danger'" size="sm">
                                        {{ endpoint.is_active ? t('state.active') : (endpoint.auto_disabled_at ? t('state.autoPaused') : t('state.paused')) }}
                                    </Badge>
                                    <div v-if="endpoint.is_active && endpoint.consecutive_failures > 0" class="webhooks-plus-faint">
                                        {{ t('dashboard.failingStreak', { count: endpoint.consecutive_failures }) }}
                                    </div>
                                </td>
                                <td class="webhooks-plus-num">{{ number(endpoint.deliveries.succeeded) }}</td>
                                <td class="webhooks-plus-num">{{ number(endpoint.deliveries.failed) }}</td>
                                <td class="webhooks-plus-num">{{ number(endpoint.deliveries.pending) }}</td>
                                <td class="webhooks-plus-num">
                                    <span class="webhooks-plus-rate" :class="rateClass(endpoint.success_rate)">{{ endpoint.success_rate === null ? '-' : percent(endpoint.success_rate) }}</span>
                                </td>
                                <td class="webhooks-plus-num">{{ endpoint.avg_ms === null ? '-' : ms(endpoint.avg_ms) }}</td>
                                <td class="webhooks-plus-num">{{ endpoint.p95_ms === null ? '-' : ms(endpoint.p95_ms) }}</td>
                                <td class="webhooks-plus-nowrap webhooks-plus-muted">{{ endpoint.last_failure_at ? dateTime(endpoint.last_failure_at) : '-' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
