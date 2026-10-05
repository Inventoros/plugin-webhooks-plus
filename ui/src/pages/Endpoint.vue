<script setup>
// One endpoint: its figures, recent failures, the delivery log with replay,
// bulk replay of failed deliveries, test fires, pause and resume.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { dateTime, fill, ms, number, percent, rateClass, statusVariant } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge, StatTile },
    Inertia: { Head, Link, router },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Webhook endpoint' },
    endpoint: { type: Object, required: true },
    failures: { type: Array, default: () => [] },
    deliveries: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    events: { type: Array, default: () => [] },
    window: { type: Number, default: 24 },
    windows: { type: Array, default: () => [24, 168, 720] },
    bulkWindows: { type: Array, default: () => [24, 168, 720] },
    hooksAvailable: { type: Boolean, default: true },
    can: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const testEvent = ref(props.events[0]?.name ?? '');
const bulkHours = ref(props.bulkWindows[0] ?? 24);
const busy = ref(false);

const post = (url, data = {}) => {
    busy.value = true;
    router.post(url, data, { preserveScroll: true, onFinish: () => (busy.value = false) });
};

const replay = (delivery) => post(fill(props.urls.replay, delivery.id));
const testFire = () => post(props.urls.test, { event: testEvent.value });
const replayFailed = () => {
    if (window.confirm(t('endpoint.bulkConfirm', { window: t(`window.h${bulkHours.value}`) }))) post(props.urls.replayFailed, { hours: bulkHours.value });
};
const pause = () => {
    if (window.confirm(t('endpoint.pauseConfirm'))) post(props.urls.pause);
};
const resume = () => post(props.urls.resume);

const visit = (params) =>
    router.get(props.urls.self, Object.fromEntries(Object.entries({ window: props.window, ...params }).filter(([, v]) => v !== '' && v !== null && v !== undefined)), {
        preserveScroll: true,
        preserveState: true,
    });
const setStatus = (status) => visit({ status });
const older = () => visit({ status: props.filters.status, before: props.deliveries.next });
const newest = () => visit({ status: props.filters.status });
const setWindow = (hours) => visit({ window: hours, status: props.filters.status });

const statusLabel = (status) => t(`status.${status}`);
const kindLabel = (kind) => (kind ? t(`kind.${kind}`) : '');
</script>

<template>
    <Head :title="endpoint.name" />
    <AppLayout>
        <div class="webhooks-plus-page">
            <PageHeader :title="endpoint.name" :description="endpoint.host">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                    <Button v-if="urls.configure" as="Link" :href="urls.configure" variant="secondary">{{ t('endpoint.configure') }}</Button>
                    <Button v-if="urls.pause && endpoint.is_active" variant="secondary" :disabled="busy" @click="pause">{{ t('endpoint.pause') }}</Button>
                    <Button v-if="urls.resume && !endpoint.is_active" :disabled="busy" @click="resume">{{ t('endpoint.resume') }}</Button>
                </template>
            </PageHeader>

            <div v-if="!endpoint.is_active" class="webhooks-plus-notice webhooks-plus-notice--danger" role="status">
                <strong>{{ endpoint.auto_disabled_at ? t('state.autoPaused') : t('state.paused') }}.</strong>
                {{ endpoint.disabled_reason || t('endpoint.pausedHelp') }}
            </div>
            <div v-else-if="endpoint.consecutive_failures > 0" class="webhooks-plus-notice webhooks-plus-notice--warning" role="status">
                {{ t('dashboard.failingStreak', { count: endpoint.consecutive_failures }) }}
            </div>
            <div v-if="!hooksAvailable" class="webhooks-plus-notice webhooks-plus-notice--warning" role="status">{{ t('common.hooksMissing') }}</div>

            <div class="webhooks-plus-toolbar" role="group" :aria-label="t('window.label')">
                <span class="webhooks-plus-muted">{{ t('window.label') }}</span>
                <div class="webhooks-plus-segmented">
                    <label v-for="hours in windows" :key="hours">
                        <input type="radio" name="window" :value="hours" :checked="hours === window" @change="setWindow(hours)" />
                        {{ t(`window.h${hours}`) }}
                    </label>
                </div>
            </div>

            <div class="webhooks-plus-tiles">
                <StatTile :label="t('dashboard.successRate')" :value="endpoint.success_rate === null ? '-' : percent(endpoint.success_rate)" />
                <StatTile :label="t('dashboard.delivered')" :value="number(endpoint.deliveries.succeeded)" />
                <StatTile :label="t('dashboard.failed')" :value="number(endpoint.deliveries.failed)" />
                <StatTile :label="t('dashboard.avgLatency')" :value="endpoint.avg_ms === null ? '-' : ms(endpoint.avg_ms)" :hint="endpoint.p95_ms === null ? null : t('endpoint.p95Hint', { value: ms(endpoint.p95_ms) })" />
            </div>

            <div v-if="can.replay" class="webhooks-plus-split">
                <Card>
                    <h2 class="webhooks-plus-section-title">{{ t('endpoint.testTitle') }}</h2>
                    <p class="webhooks-plus-help">{{ t('endpoint.testHelp') }}</p>
                    <form class="webhooks-plus-inline-form" @submit.prevent="testFire">
                        <label for="whp-test-event" class="webhooks-plus-visually-hidden">{{ t('endpoint.event') }}</label>
                        <select id="whp-test-event" v-model="testEvent" class="webhooks-plus-select" required>
                            <option v-for="event in events" :key="event.name" :value="event.name">{{ event.name }}</option>
                        </select>
                        <Button type="submit" :disabled="busy || !testEvent || !endpoint.is_active">{{ t('endpoint.sendTest') }}</Button>
                    </form>
                </Card>
                <Card>
                    <h2 class="webhooks-plus-section-title">{{ t('endpoint.bulkTitle') }}</h2>
                    <p class="webhooks-plus-help">{{ t('endpoint.bulkHelp') }}</p>
                    <form class="webhooks-plus-inline-form" @submit.prevent="replayFailed">
                        <label for="whp-bulk" class="webhooks-plus-visually-hidden">{{ t('window.label') }}</label>
                        <select id="whp-bulk" v-model.number="bulkHours" class="webhooks-plus-select">
                            <option v-for="hours in bulkWindows" :key="hours" :value="hours">{{ t(`window.h${hours}`) }}</option>
                        </select>
                        <Button type="submit" variant="secondary" :disabled="busy || !endpoint.is_active">{{ t('endpoint.replayFailed') }}</Button>
                    </form>
                </Card>
            </div>

            <Card v-if="failures.length">
                <h2 class="webhooks-plus-section-title">{{ t('endpoint.recentFailures') }}</h2>
                <div class="webhooks-plus-table-wrap">
                    <table class="webhooks-plus-table">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">{{ t('endpoint.event') }}</th>
                                <th scope="col">{{ t('endpoint.error') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.attempts') }}</th>
                                <th scope="col">{{ t('endpoint.when') }}</th>
                                <th scope="col"><span class="webhooks-plus-visually-hidden">{{ t('endpoint.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="failure in failures" :key="failure.id">
                                <td><Link :href="fill(urls.delivery, failure.id)" class="webhooks-plus-link">{{ failure.id }}</Link></td>
                                <td class="webhooks-plus-code">{{ failure.event }}</td>
                                <td>{{ failure.error }}</td>
                                <td class="webhooks-plus-num">{{ failure.attempts }}</td>
                                <td class="webhooks-plus-nowrap webhooks-plus-muted">{{ dateTime(failure.created_at) }}</td>
                                <td class="webhooks-plus-num">
                                    <Button v-if="urls.replay" size="xs" variant="ghost" :disabled="busy || !endpoint.is_active" @click="replay(failure)">{{ t('endpoint.replay') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Card>
                <div class="webhooks-plus-task-head">
                    <h2 class="webhooks-plus-section-title">{{ t('endpoint.log') }}</h2>
                    <div class="webhooks-plus-segmented" role="group" :aria-label="t('endpoint.statusFilter')">
                        <label v-for="status in ['', 'success', 'failed', 'pending']" :key="status || 'all'">
                            <input type="radio" name="status" :value="status" :checked="(filters.status || '') === status" @change="setStatus(status)" />
                            {{ status ? statusLabel(status) : t('endpoint.all') }}
                        </label>
                    </div>
                </div>
                <div v-if="deliveries.data.length === 0" class="webhooks-plus-empty">{{ t('endpoint.noDeliveries') }}</div>
                <div v-else class="webhooks-plus-table-wrap">
                    <table class="webhooks-plus-table">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">{{ t('endpoint.event') }}</th>
                                <th scope="col">{{ t('endpoint.status') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.code') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.attempts') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.latency') }}</th>
                                <th scope="col">{{ t('endpoint.when') }}</th>
                                <th scope="col"><span class="webhooks-plus-visually-hidden">{{ t('endpoint.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="delivery in deliveries.data" :key="delivery.id">
                                <td><Link :href="fill(urls.delivery, delivery.id)" class="webhooks-plus-link">{{ delivery.id }}</Link></td>
                                <td>
                                    <span class="webhooks-plus-code">{{ delivery.event }}</span>
                                    <div v-if="delivery.kind" class="webhooks-plus-faint">
                                        {{ kindLabel(delivery.kind) }}<template v-if="delivery.replay_of"> {{ t('endpoint.of', { id: delivery.replay_of }) }}</template>
                                    </div>
                                </td>
                                <td>
                                    <Badge :variant="statusVariant(delivery.status)" size="sm">{{ statusLabel(delivery.status) }}</Badge>
                                    <div v-if="delivery.error" class="webhooks-plus-faint">{{ delivery.error }}</div>
                                </td>
                                <td class="webhooks-plus-num">{{ delivery.status_code ?? '-' }}</td>
                                <td class="webhooks-plus-num">{{ delivery.attempts }}</td>
                                <td class="webhooks-plus-num">{{ delivery.duration_ms === null || delivery.duration_ms === undefined ? '-' : ms(delivery.duration_ms) }}</td>
                                <td class="webhooks-plus-nowrap webhooks-plus-muted">{{ dateTime(delivery.created_at) }}</td>
                                <td class="webhooks-plus-num">
                                    <Button v-if="urls.replay" size="xs" variant="ghost" :disabled="busy || !endpoint.is_active" @click="replay(delivery)">{{ t('endpoint.replay') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="webhooks-plus-toolbar webhooks-plus-toolbar--end" style="margin-top: 0.75rem">
                    <Button v-if="filters.before" size="sm" variant="ghost" @click="newest">{{ t('endpoint.newest') }}</Button>
                    <Button v-if="deliveries.next" size="sm" variant="secondary" @click="older">{{ t('endpoint.older') }}</Button>
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
