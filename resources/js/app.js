import './bootstrap';
import '../css/app.css';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { installThemeBridge } from './press/themeBridge.js';

installThemeBridge();

// EA-6 U-01: the product's name, never the framework's (the release build has no VITE_APP_NAME, and the host's APP_NAME was "Laravel").
const appName = import.meta.env.VITE_APP_NAME && import.meta.env.VITE_APP_NAME !== 'Laravel' ? import.meta.env.VITE_APP_NAME : 'Dot.Press';

createInertiaApp({
    // A page that already names the product (the landing page) is not suffixed twice.
    title: (title) => (title.includes(appName) ? title : `${title} - ${appName}`),
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#F2A100',
    },
});
