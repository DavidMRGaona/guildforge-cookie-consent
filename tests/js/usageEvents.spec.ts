import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { VNode } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { trackUsage } from '@/utils/analytics';
import CookieBanner from '../../resources/js/components/CookieBanner.vue';
import CookieSettingsModal from '../../resources/js/components/CookieSettingsModal.vue';
import { saveConsent } from '../../resources/js/utils/consent-manager';
import { reloadPage } from '../../resources/js/utils/page';
import { bannerConfig, category, storeConsent, texts } from './support/fixtures';

vi.mock('@/utils/analytics', () => ({ trackUsage: vi.fn() }));
vi.mock('../../resources/js/utils/page', () => ({ reloadPage: vi.fn() }));

vi.mock('@/components/knowledge/HelpLink.vue', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            name: 'HelpLink',
            props: { guide: { type: String, required: true } },
            setup() {
                return (): VNode => h('a', '?');
            },
        }),
    };
});

const categories = [category('necessary', { isRequired: true }), category('analytics')];
const fetchMock = vi.fn();

let wrapper: VueWrapper | null = null;

function mountBanner(): VueWrapper {
    wrapper = mount(CookieBanner, {
        props: { cookieConsent: { categories, config: bannerConfig() } },
        global: { stubs: { teleport: true } },
        attachTo: document.body,
    });

    return wrapper;
}

async function click(banner: VueWrapper, label: string): Promise<void> {
    await banner
        .findAll('button')
        .find((button) => button.text() === label)
        ?.trigger('click');
    await flushPromises();
}

function sentBody(): Record<string, unknown> {
    return JSON.parse(String(fetchMock.mock.calls.at(-1)?.[1]?.body)) as Record<string, unknown>;
}

function opened(): unknown[] {
    return vi
        .mocked(trackUsage)
        .mock.calls.filter(([name]) => name === 'cookie-consent.preferences.opened')
        .map(([, data]) => data);
}

function shown(): number {
    return vi
        .mocked(trackUsage)
        .mock.calls.filter(([name]) => name === 'cookie-consent.banner.shown').length;
}

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    document.cookie = 'guildforge_cookie_consent=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/';
    vi.mocked(trackUsage).mockClear();
    vi.mocked(reloadPage).mockClear();
    fetchMock.mockReset();
    fetchMock.mockResolvedValue(new Response('{}', { status: 201 }));
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    window.history.replaceState(null, '', '/');
    vi.unstubAllGlobals();
});

describe('cookie-consent.preferences.opened', () => {
    it('says it came from the banner button', async () => {
        const banner = mountBanner();

        await click(banner, texts.settings);

        expect(opened()).toEqual([{ via: 'banner' }]);
    });

    it('says it came from the floating button', async () => {
        storeConsent({ necessary: true, analytics: false });
        const banner = mountBanner();

        await banner.find(`button[aria-label="${texts.preferences}"]`).trigger('click');

        expect(opened()).toEqual([{ via: 'floating' }]);
    });

    it('says it came from a link to the preferences', async () => {
        storeConsent({ necessary: true, analytics: false });
        mountBanner();
        const link = document.createElement('a');
        link.href = `${window.location.origin}/cookie-preferences`;
        document.body.appendChild(link);

        link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        await flushPromises();

        expect(opened()).toEqual([{ via: 'link' }]);
        link.remove();
    });

    it('says it came from the anchor', async () => {
        storeConsent({ necessary: true, analytics: false });
        window.history.replaceState(null, '', '/#preferencias-cookies');

        mountBanner();
        await flushPromises();

        expect(opened()).toEqual([{ via: 'anchor' }]);
    });
});

describe('cookie-consent.banner.shown', () => {
    it('is sent once when the banner shows, without properties', async () => {
        mountBanner();
        await flushPromises();

        expect(shown()).toBe(1);
        expect(vi.mocked(trackUsage)).toHaveBeenCalledWith('cookie-consent.banner.shown');
    });

    it('is sent once per tab, however many pages show the banner', async () => {
        mountBanner();
        await flushPromises();
        wrapper?.unmount();
        mountBanner();
        await flushPromises();

        expect(shown()).toBe(1);
    });

    it('is not sent when the visitor already chose', async () => {
        storeConsent({ necessary: true, analytics: false });

        mountBanner();
        await flushPromises();

        expect(shown()).toBe(0);
    });

    it('sends nothing when the tab cannot remember it', async () => {
        vi.stubGlobal('sessionStorage', {
            getItem: () => {
                throw new Error('blocked');
            },
            setItem: () => undefined,
        });

        mountBanner();
        await flushPromises();

        expect(shown()).toBe(0);
    });

    it('sends nothing when the tab cannot store the mark', async () => {
        vi.stubGlobal('sessionStorage', {
            getItem: () => null,
            setItem: () => {
                throw new Error('full');
            },
        });

        mountBanner();
        await flushPromises();

        expect(shown()).toBe(0);
    });
});

describe('where the choice was made', () => {
    it('sends the banner as the surface of its buttons', async () => {
        const banner = mountBanner();

        await click(banner, texts.acceptAll);

        expect(sentBody().surface).toBe('banner');
    });

    it('sends the preferences as the surface of the window', async () => {
        const banner = mountBanner();

        await click(banner, texts.settings);
        banner
            .findComponent(CookieSettingsModal)
            .vm.$emit('save', { necessary: true, analytics: true });
        await flushPromises();

        expect(sentBody().surface).toBe('preferences');
    });

    it('carries the surface in the POST body', async () => {
        await saveConsent({ necessary: true }, 1, 'preferences');

        expect(sentBody().surface).toBe('preferences');
    });

    it('leaves it out when nobody says', async () => {
        await saveConsent({ necessary: true }, 1);

        expect(sentBody()).not.toHaveProperty('surface');
    });
});
