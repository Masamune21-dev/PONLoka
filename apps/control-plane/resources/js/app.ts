import FeedbackHost from "./FeedbackHost.vue";
import "@fontsource/ibm-plex-sans/latin-400.css";
import "@fontsource/ibm-plex-sans/latin-600.css";
import "@fontsource/ibm-plex-mono/latin-400.css";
import "../css/app.css";
import { createInertiaApp } from "@inertiajs/vue3";
import { createApp, h } from "vue";
import type { DefineComponent } from "vue";
const pages = import.meta.glob<DefineComponent>(
    "./{Landing,Login,Network}.vue",
    {
        eager: false,
        import: "default",
    },
);
createInertiaApp({
    resolve: (name) => pages["./" + name + ".vue"](),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => [h(App, props), h(FeedbackHost)] })
            .use(plugin)
            .mount(el);
    },
});
