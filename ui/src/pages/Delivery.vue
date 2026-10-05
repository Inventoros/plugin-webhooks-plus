<script setup>
// One delivery: status, every attempt with its latency, replays, and (for
// managers) the payload and the receiver's response.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { dateTime, fill, ms, pretty, statusVariant } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge },
    Inertia: { Head, Link, router },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Webhook delivery' },
    delivery: { type: Object, required: true },
    webhook: { type: Object, required: true },
    timeline: { type: Array, default: () => [] },
    replays: { type: Array, default: () => [] },
    can: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const busy = ref(false);
const replay = () => {
    busy.value = true;
    router.post(props.urls.replay, {}, { preserveScroll: true, onFinish: () => (busy.value = false) });
};
</script>

<template>
    <Head :title="t('delivery.title', { id: delivery.id })" />
    <AppLayout>
        <div class="webhooks-plus-page">
            <PageHeader :title="t('delivery.title', { id: delivery.id })" :description="`${webhook.name} - ${delivery.event}`">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                    <Button v-if="urls.replay" :disabled="busy || !webhook.is_active" @click="replay">{{ t('endpoint.replay') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <dl class="webhooks-plus-form-row">
                    <div class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('endpoint.status') }}</dt>
                        <dd><Badge :variant="statusVariant(delivery.status)">{{ t(`status.${delivery.status}`) }}</Badge></dd>
                    </div>
                    <div class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('endpoint.code') }}</dt>
                        <dd>{{ delivery.status_code ?? '-' }}</dd>
                    </div>
                    <div class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('endpoint.attempts') }}</dt>
                        <dd>{{ delivery.attempts }}</dd>
                    </div>
                    <div class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('delivery.eventId') }}</dt>
                        <dd class="webhooks-plus-code">{{ delivery.event_id ?? '-' }}</dd>
                    </div>
                    <div class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('delivery.created') }}</dt>
                        <dd>{{ dateTime(delivery.created_at) }}</dd>
                    </div>
                    <div v-if="delivery.next_retry_at && delivery.status === 'pending'" class="webhooks-plus-field">
                        <dt class="webhooks-plus-faint">{{ t('delivery.nextRetry') }}</dt>
                        <dd>{{ dateTime(delivery.next_retry_at) }}</dd>
                    </div>
                </dl>
                <p v-if="delivery.error" class="webhooks-plus-error" style="margin-top: 0.75rem">{{ delivery.error }}</p>
                <p v-if="delivery.kind" class="webhooks-plus-muted" style="margin-top: 0.75rem">
                    {{ t(`kind.${delivery.kind}`) }}
                    <template v-if="delivery.replay_of">
                        {{ t('endpoint.of', { id: '' }) }}<Link :href="fill(urls.delivery, delivery.replay_of)" class="webhooks-plus-link">#{{ delivery.replay_of }}</Link>
                    </template>
                </p>
            </Card>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('delivery.attempts') }}</h2>
                <div v-if="timeline.length === 0" class="webhooks-plus-empty">{{ t('delivery.noAttempts') }}</div>
                <div v-else class="webhooks-plus-table-wrap">
                    <table class="webhooks-plus-table">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">{{ t('endpoint.status') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.code') }}</th>
                                <th scope="col" class="webhooks-plus-num">{{ t('endpoint.latency') }}</th>
                                <th scope="col">{{ t('endpoint.when') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in timeline" :key="row.at + row.attempt">
                                <td>{{ row.attempt }}</td>
                                <td>
                                    <Badge :variant="row.successful ? 'success' : 'danger'" size="sm">{{ row.successful ? t('status.success') : t('status.failed') }}</Badge>
                                    <div v-if="row.error" class="webhooks-plus-faint">{{ row.error }}</div>
                                </td>
                                <td class="webhooks-plus-num">{{ row.status_code ?? '-' }}</td>
                                <td class="webhooks-plus-num">{{ ms(row.duration_ms) }}</td>
                                <td class="webhooks-plus-nowrap webhooks-plus-muted">{{ dateTime(row.at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Card v-if="replays.length">
                <h2 class="webhooks-plus-section-title">{{ t('delivery.replays') }}</h2>
                <ul class="webhooks-plus-meta" style="flex-direction: column">
                    <li v-for="row in replays" :key="row.id">
                        <Link :href="fill(urls.delivery, row.id)" class="webhooks-plus-link">#{{ row.id }}</Link>
                        <Badge v-if="row.status" :variant="statusVariant(row.status)" size="sm" style="margin-left: 0.5rem">{{ t(`status.${row.status}`) }}</Badge>
                        <span class="webhooks-plus-faint" style="margin-left: 0.5rem">{{ dateTime(row.created_at) }}</span>
                    </li>
                </ul>
            </Card>

            <Card v-if="can.manage">
                <h2 class="webhooks-plus-section-title">{{ t('delivery.payload') }}</h2>
                <p class="webhooks-plus-help">{{ t('delivery.payloadHelp') }}</p>
                <pre class="webhooks-plus-pre">{{ pretty(delivery.payload) }}</pre>
                <h2 class="webhooks-plus-section-title" style="margin-top: 1rem">{{ t('delivery.response') }}</h2>
                <pre class="webhooks-plus-pre">{{ delivery.response_body || '-' }}</pre>
            </Card>
            <p v-else class="webhooks-plus-help">{{ t('delivery.bodiesHidden') }}</p>
        </div>
    </AppLayout>
</template>
