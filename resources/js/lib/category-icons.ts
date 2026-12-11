import {
    Bot,
    Briefcase,
    Camera,
    Clapperboard,
    Code,
    Gamepad2,
    GraduationCap,
    KeyRound,
    Monitor,
    MonitorPlay,
    Music,
    Palette,
    ShieldCheck,
    Tag,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { createElement } from 'react';

/**
 * Categories carry no icon of their own, so one is picked from the words in
 * the slug. Rules run in order and the first match wins; a category no rule
 * covers gets the generic tag.
 */
const CATEGORY_ICON_RULES: ReadonlyArray<[words: string[], icon: LucideIcon]> =
    [
        [['ai', 'chatbot', 'gpt'], Bot],
        [['video', 'film'], Clapperboard],
        [['streaming', 'stream', 'tv', 'ott'], MonitorPlay],
        [['music', 'audio', 'spotify'], Music],
        [['gaming', 'game', 'games'], Gamepad2],
        [['vpn', 'security', 'antivirus', 'privacy'], ShieldCheck],
        [['operating', 'os', 'windows', 'linux', 'macos'], Monitor],
        [['developer', 'dev', 'code', 'coding', 'hosting'], Code],
        [['design', 'graphics', 'photo'], Palette],
        [['creator', 'creators', 'content'], Camera],
        [['learning', 'course', 'courses', 'education'], GraduationCap],
        [['productivity', 'office', 'business'], Briefcase],
        [['account', 'accounts', 'login', 'subscription'], KeyRound],
    ];

/** The SVG icon for a category, chosen from its slug. */
export function CategoryIcon({
    slug,
    className,
}: {
    slug: string;
    className?: string;
}) {
    return createElement(categoryIcon(slug), {
        className,
        'aria-hidden': true,
    });
}

function categoryIcon(slug: string): LucideIcon {
    const words = slug.toLowerCase().split('-');

    for (const [keywords, icon] of CATEGORY_ICON_RULES) {
        if (keywords.some((keyword) => words.includes(keyword))) {
            return icon;
        }
    }

    return Tag;
}
