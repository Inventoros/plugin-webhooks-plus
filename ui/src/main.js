// Runtime UI bundle of the Webhooks+ plugin.
//
// Inventoros imports dist/plugin.js while the plugin is active and calls this
// default export with an SDK scoped to the plugin (see the core guide,
// docs/PLUGIN_DEVELOPMENT.md, "The runtime bundle").
import './styles.css';
import Dashboard from './pages/Dashboard.vue';
import Endpoint from './pages/Endpoint.vue';
import Configure from './pages/Configure.vue';
import Delivery from './pages/Delivery.vue';
import Settings from './pages/Settings.vue';
import { installMessages } from './i18n.js';

export default function setup(plugin) {
    installMessages(plugin);

    // The pages register_page() names in WebhooksPlusPlugin.php.
    plugin.registerPage('Dashboard', Dashboard);
    plugin.registerPage('Endpoint', Endpoint);
    plugin.registerPage('Configure', Configure);
    plugin.registerPage('Delivery', Delivery);
    plugin.registerPage('Settings', Settings);
}
