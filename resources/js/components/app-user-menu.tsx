import { router, usePage } from '@inertiajs/react';
import { NavUser } from '@/components/nav-user';
import { UserMenuContent } from '@/components/user-menu-content';
import { useAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { useAppearance } from '@/hooks/use-appearance';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { clearCommandPaletteRecents } from '@/lib/command-palette-recents';
import i18n from '@/lib/i18n';
import { logout } from '@/routes';
import { update as updateLocale } from '@/routes/locale';
import { edit } from '@/routes/profile';
import type { User } from '@/types';

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/excubia-app/issues/new?template=bug_report.yml';

/**
 * Excubia's user menu on the registry `nav-user` item (app-ui): profile settings, language
 * (saved on the server, then applied to i18next and `<html lang>`), appearance, accessibility,
 * Report a Bug, and logout. The list preferences (#277) are in Settings → Profile (#433).
 * The registry components are generic; this wires them to Excubia's routes, hooks and shared props.
 */
function AppUserMenuContent({ user }: { user: User }) {
    const cleanup = useMobileNavigation();
    const { locale, availableLocales, projectSettings } = usePage().props;
    const { appearance, updateAppearance } = useAppearance();
    const {
        highContrastEnabled,
        reduceMotionEnabled,
        toggleHighContrast,
        toggleReduceMotion,
    } = useAccessibilityPreferences();

    const changeLocale = (next: string): void => {
        if (next === locale) {
            return;
        }

        router.patch(
            updateLocale.url(),
            { locale: next },
            {
                preserveScroll: true,
                onSuccess: () => {
                    void i18n.changeLanguage(next).then(() => {
                        document.documentElement.lang = next.replace('_', '-');
                    });
                },
            },
        );
    };

    return (
        <UserMenuContent
            user={user}
            settingsHref={edit()}
            logoutHref={logout()}
            reportBugHref={
                projectSettings.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL
            }
            onNavigate={cleanup}
            // Drop the Inertia page cache so the next user never sees this one's pages.
            onLogout={() => {
                clearCommandPaletteRecents();
                router.flushAll();
            }}
            locale={{
                current: locale,
                options: availableLocales,
                onChange: changeLocale,
            }}
            appearance={{ value: appearance, onChange: updateAppearance }}
            accessibility={{
                highContrast: highContrastEnabled,
                reduceMotion: reduceMotionEnabled,
                onToggleHighContrast: toggleHighContrast,
                onToggleReduceMotion: toggleReduceMotion,
            }}
        />
    );
}

/**
 * The sidebar user menu for the signed-in user. Excubia has no realtime connection, so the
 * avatar shows no connection dot. Version and build come from the shared Inertia props.
 */
export function AppNavUser() {
    const { auth, appVersion, appBuild } = usePage().props;

    if (!auth.user) {
        return null;
    }

    return (
        <NavUser
            user={auth.user}
            version={appVersion || 'dev'}
            build={
                appBuild
                    ? {
                          id: appBuild.id,
                          ...(appBuild.url ? { url: appBuild.url } : {}),
                      }
                    : undefined
            }
        >
            <AppUserMenuContent user={auth.user} />
        </NavUser>
    );
}
