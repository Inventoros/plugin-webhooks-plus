<script setup>
// Endpoint configuration: delivery options, custom headers, filters and
// payload templates, with a preview that sends nothing.
import { reactive, ref } from 'vue';
import { t } from '../i18n.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge },
    Inertia: { Head, router, useForm },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Configure endpoint' },
    webhook: { type: Object, required: true },
    options: { type: Object, required: true },
    filters: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    events: { type: Array, default: () => [] },
    operators: { type: Array, default: () => [] },
    templateFilters: { type: Array, default: () => [] },
    bounds: { type: Object, required: true },
    defaults: { type: Object, required: true },
    hooksAvailable: { type: Boolean, default: true },
    coreSignsTimestamps: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const eventOptions = [{ name: '*', label: t('configure.allEvents') }, ...props.events.map((e) => ({ name: e.name, label: e.name }))];
const noValue = ['exists', 'missing'];
const templateExample = [
    '{',
    '  "ref": "{{ data.order.order_number }}",',
    '  "total": "{{ data.order.total | float }}",',
    '  "channel": "{{ data.order.channel | default:"web" }}",',
    '  "summary": "Order {{ data.order.order_number }} ({{ data.order.items | count }} lines)"',
    '}',
].join('\n');
const listValue = ['in', 'not_in'];

// ---- Delivery options -------------------------------------------------
const options = useForm({
    timeout_seconds: props.options.timeout_seconds ?? '',
    max_attempts: props.options.max_attempts ?? '',
    backoff: (props.options.backoff ?? []).join(', '),
    signature_v2: Boolean(props.options.signature_v2),
    auto_disable_after: props.options.auto_disable_after ?? '',
});
const blankToNull = (value) => (value === '' || value === null ? null : Number(value));
const saveOptions = () =>
    options
        .transform((data) => ({
            timeout_seconds: blankToNull(data.timeout_seconds),
            max_attempts: blankToNull(data.max_attempts),
            backoff: String(data.backoff).split(',').map((s) => s.trim()).filter(Boolean).map(Number),
            ...(props.coreSignsTimestamps ? {} : { signature_v2: data.signature_v2 }),
            auto_disable_after: blankToNull(data.auto_disable_after),
        }))
        .post(props.urls.options, { preserveScroll: true });

// ---- Custom headers ---------------------------------------------------
const headers = ref(props.options.header_names.map((name) => ({ name, value: '', stored: true })));
const headerErrors = ref({});
const addHeader = () => headers.value.push({ name: '', value: '', stored: false });
const removeHeader = (index) => headers.value.splice(index, 1);
const saveHeaders = () =>
    router.post(
        props.urls.headers,
        { headers: headers.value.map((h) => ({ name: h.name.trim(), value: h.stored && h.value === '' ? null : h.value })) },
        { preserveScroll: true, onError: (errors) => (headerErrors.value = errors), onSuccess: () => (headerErrors.value = {}) },
    );

// ---- Filters ----------------------------------------------------------
const encodeValue = (condition) => {
    if (noValue.includes(condition.operator)) return undefined;
    if (listValue.includes(condition.operator)) {
        return String(condition.value).split(',').map((s) => s.trim()).filter((s) => s !== '').map(parseScalar);
    }
    return parseScalar(condition.value);
};
const parseScalar = (raw) => {
    const text = String(raw ?? '').trim();
    if (text === 'true') return true;
    if (text === 'false') return false;
    if (text === 'null') return null;
    if (text !== '' && !Number.isNaN(Number(text))) return Number(text);
    return text;
};
const decodeValue = (value) => (Array.isArray(value) ? value.join(', ') : value === null || value === undefined ? '' : String(value));

const filterRows = ref(
    props.filters.map((f) => ({
        event: f.event,
        match: f.match,
        is_active: f.is_active,
        conditions: f.conditions.map((c) => ({ path: c.path, operator: c.operator, value: decodeValue(c.value) })),
    })),
);
const filterErrors = ref({});
const addFilter = () => filterRows.value.push({ event: props.events[0]?.name ?? '*', match: 'all', is_active: true, conditions: [{ path: '', operator: 'eq', value: '' }] });
const removeFilter = (index) => filterRows.value.splice(index, 1);
const addCondition = (filter) => filter.conditions.push({ path: '', operator: 'eq', value: '' });
const removeCondition = (filter, index) => filter.conditions.splice(index, 1);
const serializeFilters = () =>
    filterRows.value.map((f) => ({
        event: f.event,
        match: f.match,
        is_active: f.is_active,
        conditions: f.conditions.map((c) => {
            const out = { path: c.path.trim(), operator: c.operator };
            const value = encodeValue(c);
            if (value !== undefined) out.value = value;
            return out;
        }),
    }));
const saveFilters = () =>
    router.post(props.urls.filters, { filters: serializeFilters() }, { preserveScroll: true, onError: (e) => (filterErrors.value = e), onSuccess: () => (filterErrors.value = {}) });

// ---- Templates --------------------------------------------------------
const templateRows = ref(
    props.templates.map((tpl) => ({
        event: tpl.event,
        mode: tpl.mode,
        is_active: tpl.is_active,
        fields: tpl.mode === 'fields' ? (tpl.definition.fields ?? []).join('\n') : 'id\nevent\ntimestamp\ndata',
        json: tpl.mode === 'map' ? JSON.stringify(tpl.definition.template, null, 2) : '{\n  "id": "{{ id }}",\n  "event": "{{ event }}"\n}',
    })),
);
const templateErrors = ref({});
const addTemplate = () =>
    templateRows.value.push({ event: '*', mode: 'fields', is_active: true, fields: 'id\nevent\ntimestamp\ndata', json: '{\n  "id": "{{ id }}",\n  "event": "{{ event }}"\n}' });
const removeTemplate = (index) => templateRows.value.splice(index, 1);
const definitionOf = (row) => {
    if (row.mode === 'fields') {
        return { fields: row.fields.split('\n').map((s) => s.trim()).filter(Boolean) };
    }
    return { template: JSON.parse(row.json) };
};
const saveTemplates = () => {
    let templates;
    try {
        templates = templateRows.value.map((row) => ({ event: row.event, mode: row.mode, is_active: row.is_active, definition: definitionOf(row) }));
    } catch (error) {
        templateErrors.value = { templates: t('configure.invalidJson', { message: error.message }) };
        return;
    }
    router.post(props.urls.templates, { templates }, { preserveScroll: true, onError: (e) => (templateErrors.value = e), onSuccess: () => (templateErrors.value = {}) });
};

// ---- Preview ----------------------------------------------------------
const preview = reactive({ event: props.events[0]?.name ?? '', deliveryId: '', templateIndex: templateRows.value.length ? 0 : -1, result: null, error: null, loading: false });
const runPreview = async () => {
    preview.loading = true;
    preview.error = null;
    preview.result = null;
    try {
        const row = templateRows.value[preview.templateIndex];
        const payload = { event: preview.event, filters: serializeFilters() };
        if (preview.deliveryId) payload.delivery_id = Number(preview.deliveryId);
        if (row) payload.template = { mode: row.mode, definition: definitionOf(row) };
        const { data } = await window.axios.post(props.urls.preview, payload);
        preview.result = data;
    } catch (error) {
        preview.error = error?.response?.data?.message ?? error.message;
    } finally {
        preview.loading = false;
    }
};

const errorsUnder = (bag, prefix) => Object.entries(bag).filter(([key]) => key === prefix || key.startsWith(`${prefix}.`)).map(([, message]) => message);
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="webhooks-plus-page">
            <PageHeader :title="t('configure.title', { name: webhook.name })" :description="webhook.host">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <div v-if="!hooksAvailable" class="webhooks-plus-notice webhooks-plus-notice--warning" role="status">{{ t('common.hooksMissing') }}</div>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('configure.delivery') }}</h2>
                <form class="webhooks-plus-form" @submit.prevent="saveOptions">
                    <div class="webhooks-plus-form-row">
                        <div class="webhooks-plus-field">
                            <label for="whp-timeout" class="webhooks-plus-label">{{ t('configure.timeout') }}</label>
                            <input id="whp-timeout" v-model="options.timeout_seconds" class="webhooks-plus-input" type="number" :min="bounds.timeout[0]" :max="bounds.timeout[1]" :placeholder="String(defaults.timeout_seconds)" />
                        </div>
                        <div class="webhooks-plus-field">
                            <label for="whp-attempts" class="webhooks-plus-label">{{ t('configure.attempts') }}</label>
                            <input id="whp-attempts" v-model="options.max_attempts" class="webhooks-plus-input" type="number" :min="bounds.attempts[0]" :max="bounds.attempts[1]" :placeholder="String(defaults.max_attempts)" />
                        </div>
                        <div class="webhooks-plus-field">
                            <label for="whp-disable" class="webhooks-plus-label">{{ t('configure.autoDisable') }}</label>
                            <input id="whp-disable" v-model="options.auto_disable_after" class="webhooks-plus-input" type="number" :min="bounds.autoDisable[0]" :max="bounds.autoDisable[1]" :placeholder="String(defaults.auto_disable_after)" />
                        </div>
                    </div>
                    <div class="webhooks-plus-field">
                        <label for="whp-backoff" class="webhooks-plus-label">{{ t('configure.backoff') }}</label>
                        <input id="whp-backoff" v-model="options.backoff" class="webhooks-plus-input" :placeholder="defaults.backoff.join(', ')" />
                        <p class="webhooks-plus-help">{{ t('configure.backoffHelp', { min: bounds.backoff[0], max: bounds.backoff[1] }) }}</p>
                    </div>
                    <p class="webhooks-plus-help">{{ t('configure.blankHelp') }}</p>
                    <p v-if="coreSignsTimestamps" class="webhooks-plus-help">{{ t('configure.signatureV2Core') }}</p>
                    <label v-else class="webhooks-plus-check">
                        <input v-model="options.signature_v2" type="checkbox" />
                        <span>{{ t('configure.signatureV2') }}<br /><span class="webhooks-plus-help">{{ t('configure.signatureV2Help') }}</span></span>
                    </label>
                    <p v-for="(message, field) in options.errors" :key="field" class="webhooks-plus-error">{{ message }}</p>
                    <div><Button type="submit" :disabled="options.processing">{{ t('common.save') }}</Button></div>
                </form>
            </Card>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('configure.headers') }}</h2>
                <p class="webhooks-plus-help">{{ t('configure.headersHelp', { max: bounds.headers }) }}</p>
                <form class="webhooks-plus-form" style="max-width: none" @submit.prevent="saveHeaders">
                    <div v-for="(header, index) in headers" :key="index" class="webhooks-plus-inline-form">
                        <label :for="`whp-hn-${index}`" class="webhooks-plus-visually-hidden">{{ t('configure.headerName') }}</label>
                        <input :id="`whp-hn-${index}`" v-model="header.name" class="webhooks-plus-input" :placeholder="t('configure.headerName')" maxlength="64" :readonly="header.stored" required />
                        <label :for="`whp-hv-${index}`" class="webhooks-plus-visually-hidden">{{ t('configure.headerValue') }}</label>
                        <input
                            :id="`whp-hv-${index}`"
                            v-model="header.value"
                            class="webhooks-plus-input"
                            type="password"
                            autocomplete="off"
                            style="flex: 1"
                            :placeholder="header.stored ? t('configure.headerKept') : t('configure.headerValue')"
                            :required="!header.stored"
                        />
                        <Button type="button" size="sm" variant="ghost" @click="removeHeader(index)">{{ t('common.remove') }}</Button>
                    </div>
                    <p v-for="message in errorsUnder(headerErrors, 'headers')" :key="message" class="webhooks-plus-error">{{ message }}</p>
                    <div class="webhooks-plus-toolbar">
                        <Button type="button" variant="secondary" size="sm" :disabled="headers.length >= bounds.headers" @click="addHeader">{{ t('configure.addHeader') }}</Button>
                        <Button type="submit">{{ t('common.save') }}</Button>
                    </div>
                </form>
            </Card>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('configure.filters') }}</h2>
                <p class="webhooks-plus-help">{{ t('configure.filtersHelp') }}</p>
                <form class="webhooks-plus-form" style="max-width: none; margin-top: 0.75rem" @submit.prevent="saveFilters">
                    <div v-for="(filter, fi) in filterRows" :key="fi" class="webhooks-plus-block">
                        <div class="webhooks-plus-inline-form">
                            <label :for="`whp-fe-${fi}`" class="webhooks-plus-label">{{ t('configure.whenEvent') }}</label>
                            <select :id="`whp-fe-${fi}`" v-model="filter.event" class="webhooks-plus-select">
                                <option v-for="option in eventOptions" :key="option.name" :value="option.name">{{ option.label }}</option>
                            </select>
                            <label :for="`whp-fm-${fi}`" class="webhooks-plus-label">{{ t('configure.match') }}</label>
                            <select :id="`whp-fm-${fi}`" v-model="filter.match" class="webhooks-plus-select">
                                <option value="all">{{ t('configure.matchAll') }}</option>
                                <option value="any">{{ t('configure.matchAny') }}</option>
                            </select>
                            <label class="webhooks-plus-check"><input v-model="filter.is_active" type="checkbox" /> {{ t('configure.active') }}</label>
                            <Button type="button" size="sm" variant="ghost" @click="removeFilter(fi)">{{ t('configure.removeFilter') }}</Button>
                        </div>
                        <div v-for="(condition, ci) in filter.conditions" :key="ci" class="webhooks-plus-condition">
                            <input v-model="condition.path" class="webhooks-plus-input webhooks-plus-code" :aria-label="t('configure.path')" placeholder="data.order.total" required />
                            <select v-model="condition.operator" class="webhooks-plus-select" :aria-label="t('configure.operator')">
                                <option v-for="op in operators" :key="op" :value="op">{{ t(`operators.${op}`) }}</option>
                            </select>
                            <input
                                v-model="condition.value"
                                class="webhooks-plus-input"
                                :aria-label="t('configure.value')"
                                :disabled="noValue.includes(condition.operator)"
                                :placeholder="listValue.includes(condition.operator) ? t('configure.listPlaceholder') : t('configure.valuePlaceholder')"
                            />
                            <Button type="button" size="xs" variant="ghost" :aria-label="t('common.remove')" @click="removeCondition(filter, ci)">{{ t('common.remove') }}</Button>
                        </div>
                        <div><Button type="button" size="xs" variant="secondary" @click="addCondition(filter)">{{ t('configure.addCondition') }}</Button></div>
                        <p v-for="message in errorsUnder(filterErrors, `filters.${fi}`)" :key="message" class="webhooks-plus-error">{{ message }}</p>
                    </div>
                    <p v-if="filterRows.length === 0" class="webhooks-plus-empty">{{ t('configure.noFilters') }}</p>
                    <div class="webhooks-plus-toolbar">
                        <Button type="button" variant="secondary" size="sm" @click="addFilter">{{ t('configure.addFilter') }}</Button>
                        <Button type="submit">{{ t('common.save') }}</Button>
                    </div>
                </form>
            </Card>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('configure.templates') }}</h2>
                <p class="webhooks-plus-help">{{ t('configure.templatesHelp') }}</p>
                <p class="webhooks-plus-help">{{ t('configure.templateFilters', { list: templateFilters.join(', ') }) }}</p>
                <pre class="webhooks-plus-pre" style="margin-top: 0.5rem">{{ templateExample }}</pre>
                <form class="webhooks-plus-form" style="max-width: none; margin-top: 0.75rem" @submit.prevent="saveTemplates">
                    <div v-for="(row, ti) in templateRows" :key="ti" class="webhooks-plus-block">
                        <div class="webhooks-plus-inline-form">
                            <label :for="`whp-te-${ti}`" class="webhooks-plus-label">{{ t('configure.whenEvent') }}</label>
                            <select :id="`whp-te-${ti}`" v-model="row.event" class="webhooks-plus-select">
                                <option v-for="option in eventOptions" :key="option.name" :value="option.name">{{ option.label }}</option>
                            </select>
                            <div class="webhooks-plus-segmented" role="group" :aria-label="t('configure.mode')">
                                <label><input v-model="row.mode" type="radio" value="fields" :name="`whp-mode-${ti}`" /> {{ t('configure.modeFields') }}</label>
                                <label><input v-model="row.mode" type="radio" value="map" :name="`whp-mode-${ti}`" /> {{ t('configure.modeMap') }}</label>
                            </div>
                            <label class="webhooks-plus-check"><input v-model="row.is_active" type="checkbox" /> {{ t('configure.active') }}</label>
                            <Button type="button" size="sm" variant="ghost" @click="removeTemplate(ti)">{{ t('common.remove') }}</Button>
                        </div>
                        <template v-if="row.mode === 'fields'">
                            <label :for="`whp-tf-${ti}`" class="webhooks-plus-label">{{ t('configure.fieldsLabel') }}</label>
                            <textarea :id="`whp-tf-${ti}`" v-model="row.fields" class="webhooks-plus-textarea" spellcheck="false"></textarea>
                        </template>
                        <template v-else>
                            <label :for="`whp-tj-${ti}`" class="webhooks-plus-label">{{ t('configure.mapLabel') }}</label>
                            <textarea :id="`whp-tj-${ti}`" v-model="row.json" class="webhooks-plus-textarea" spellcheck="false"></textarea>
                        </template>
                        <p v-for="message in errorsUnder(templateErrors, `templates.${ti}`)" :key="message" class="webhooks-plus-error">{{ message }}</p>
                    </div>
                    <p v-if="templateErrors.templates" class="webhooks-plus-error">{{ templateErrors.templates }}</p>
                    <p v-if="templateRows.length === 0" class="webhooks-plus-empty">{{ t('configure.noTemplates') }}</p>
                    <div class="webhooks-plus-toolbar">
                        <Button type="button" variant="secondary" size="sm" @click="addTemplate">{{ t('configure.addTemplate') }}</Button>
                        <Button type="submit">{{ t('common.save') }}</Button>
                    </div>
                </form>
            </Card>

            <Card>
                <h2 class="webhooks-plus-section-title">{{ t('configure.preview') }}</h2>
                <p class="webhooks-plus-help">{{ t('configure.previewHelp') }}</p>
                <form class="webhooks-plus-inline-form" style="margin: 0.75rem 0" @submit.prevent="runPreview">
                    <label for="whp-pe" class="webhooks-plus-label">{{ t('endpoint.event') }}</label>
                    <select id="whp-pe" v-model="preview.event" class="webhooks-plus-select">
                        <option v-for="event in events" :key="event.name" :value="event.name">{{ event.name }}</option>
                    </select>
                    <label for="whp-pt" class="webhooks-plus-label">{{ t('configure.previewTemplate') }}</label>
                    <select id="whp-pt" v-model.number="preview.templateIndex" class="webhooks-plus-select">
                        <option :value="-1">{{ t('configure.noTemplate') }}</option>
                        <option v-for="(row, ti) in templateRows" :key="ti" :value="ti">{{ row.event === '*' ? t('configure.allEvents') : row.event }} ({{ row.mode }})</option>
                    </select>
                    <label for="whp-pd" class="webhooks-plus-label">{{ t('configure.previewDelivery') }}</label>
                    <input id="whp-pd" v-model="preview.deliveryId" class="webhooks-plus-input" type="number" min="1" :placeholder="t('configure.sample')" style="width: 8rem" />
                    <Button type="submit" variant="secondary" :disabled="preview.loading || !preview.event">{{ t('configure.runPreview') }}</Button>
                </form>
                <p v-if="preview.error" class="webhooks-plus-error" role="alert">{{ preview.error }}</p>
                <div v-if="preview.result" class="webhooks-plus-block">
                    <div>
                        <Badge :variant="preview.result.delivers ? 'success' : 'warning'" size="sm">
                            {{ preview.result.delivers ? t('configure.wouldSend') : t('configure.wouldSkip') }}
                        </Badge>
                    </div>
                    <pre class="webhooks-plus-pre">{{ preview.result.body }}</pre>
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
