import { defineComponent, inject, type InjectionKey, onMounted, type Plugin, type Ref, ref, watch } from 'vue';
import { Bandit, type BanditOptions } from './client.js';

const key: InjectionKey<Bandit> = Symbol('bandit');

/** Vue plugin: app.use(createBandit({ assignments })). */
export function createBandit(options: BanditOptions | Bandit = {}): Plugin {
    const bandit = options instanceof Bandit ? options : new Bandit(options);

    return {
        install(app) {
            app.provide(key, bandit);
        },
    };
}

export function useBandit(): Bandit {
    const bandit = inject(key);

    if (!bandit) {
        throw new Error('Install the bandit plugin first: app.use(createBandit()).');
    }

    return bandit;
}

/**
 * The visitor's variant. Null until it is known, and for good when the experiment is
 * unknown or nothing could be loaded.
 */
export function useVariant(experiment: string): Ref<string | null> {
    const bandit = useBandit();
    const variant = ref<string | null>(bandit.peek(experiment) ?? null);

    if (bandit.peek(experiment) === undefined) {
        bandit.variant(experiment).then((value) => (variant.value = value));
    }

    return variant;
}

/**
 * Renders the slot named after the visitor's variant, or the default slot when there is
 * none, and reports the impression once it is on screen.
 */
export const Experiment = defineComponent({
    name: 'Experiment',
    props: {
        name: { type: String, required: true },
    },
    setup(props, { slots }) {
        const bandit = useBandit();
        const variant = useVariant(props.name);
        const mounted = ref(false);

        onMounted(() => (mounted.value = true));

        watch(
            [variant, mounted],
            () => {
                if (mounted.value && variant.value !== null) {
                    bandit.impression(props.name, variant.value);
                }
            },
            { immediate: true },
        );

        return () => {
            const slot = (variant.value !== null && slots[variant.value]) || slots.default;

            return slot ? slot({ variant: variant.value }) : null;
        };
    },
});
