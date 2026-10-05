<script setup>
// Organization-wide Webhooks+ settings: delivery log retention and the
// auto-disable circuit breaker.
import { t } from '../i18n.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button },
    Inertia: { Head, useForm },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Webhooks+ settings' },
    settings: { type: Object, required: true },
    bounds: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const form = useForm({
    retention_days: props.settings.retention_days,
    include_failed: Boolean(props.settings.include_failed),
    auto_disable_after: props.settings.auto_disable_after,
    notify_on_disable: Boolean(props.settings.notify_on_disable),
});
const save = () => form.post(props.urls.update, { preserveScroll: true });
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="webhooks-plus-page">
            <PageHeader :title="t('settings.title')" :description="t('settings.description')">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <form class="webhooks-plus-form" @submit.prevent="save">
                    <h2 class="webhooks-plus-section-title">{{ t('settings.retention') }}</h2>
                    <div class="webhooks-plus-field">
                        <label for="whp-retention" class="webhooks-plus-label">{{ t('settings.retentionDays') }}</label>
                        <input id="whp-retention" v-model.number="form.retention_days" class="webhooks-plus-input" type="number" :min="bounds.retention[0]" :max="bounds.retention[1]" required style="max-width: 10rem" />
                        <p class="webhooks-plus-help">{{ t('settings.retentionHelp') }}</p>
                    </div>
                    <label class="webhooks-plus-check">
                        <input v-model="form.include_failed" type="checkbox" />
                        <span>{{ t('settings.includeFailed') }}</span>
                    </label>

                    <h2 class="webhooks-plus-section-title" style="margin-top: 0.5rem">{{ t('settings.autoDisable') }}</h2>
                    <div class="webhooks-plus-field">
                        <label for="whp-auto" class="webhooks-plus-label">{{ t('settings.autoDisableAfter') }}</label>
                        <input id="whp-auto" v-model.number="form.auto_disable_after" class="webhooks-plus-input" type="number" :min="bounds.autoDisable[0]" :max="bounds.autoDisable[1]" required style="max-width: 10rem" />
                        <p class="webhooks-plus-help">{{ t('settings.autoDisableHelp') }}</p>
                    </div>
                    <label class="webhooks-plus-check">
                        <input v-model="form.notify_on_disable" type="checkbox" />
                        <span>{{ t('settings.notify') }}</span>
                    </label>

                    <p v-for="(message, field) in form.errors" :key="field" class="webhooks-plus-error">{{ message }}</p>
                    <div><Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button></div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>
