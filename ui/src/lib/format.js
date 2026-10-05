// Small display helpers shared by the pages.

const locale = () => document.documentElement.lang || undefined;

export const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale()) : '');

export const number = (value) => (value === null || value === undefined ? '' : Number(value).toLocaleString(locale()));

export const ms = (value) => (value === null || value === undefined ? '' : `${Number(value).toLocaleString(locale())} ms`);

export const percent = (value) =>
    value === null || value === undefined ? '' : `${Number(value).toLocaleString(locale(), { maximumFractionDigits: 1 })}%`;

export const rateClass = (value) => {
    if (value === null || value === undefined) return '';
    if (value >= 99) return 'webhooks-plus-rate--good';
    if (value >= 90) return 'webhooks-plus-rate--warn';
    return 'webhooks-plus-rate--bad';
};

// Delivery status -> Badge variant (Badge: neutral, brand, success, warning, danger, info).
export const statusVariant = (status) => ({ success: 'success', failed: 'danger', pending: 'warning' })[status] ?? 'neutral';

export const fill = (pattern, id) => pattern.replace('__ID__', String(id));

export const pretty = (value) => JSON.stringify(value, null, 2);
