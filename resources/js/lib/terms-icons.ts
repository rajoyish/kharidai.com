import {
    Ban,
    CalendarClock,
    Info,
    KeySquare,
    Link2,
    Mail,
    MonitorSmartphone,
    PackageCheck,
    ReceiptText,
    ShieldAlert,
    ShieldCheck,
    ShieldOff,
    UserRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

/**
 * Keyword rules, most specific first: the first pattern found in a line of
 * terms picks its icon. "No warranty" must be tested before "warranty", and
 * warranty before activation, so "Activation warranty valid for 8 hours"
 * reads as a warranty.
 */
const rules: [RegExp, LucideIcon][] = [
    [
        /\bno (warranty|guarantee|replacement)\b|\bnot covered\b|\bvoid\b/i,
        ShieldOff,
    ],
    [/\bwarranty\b.*\bexclud|\bexclud.*\bwarranty\b/i, ShieldAlert],
    [/\bwarrant|\bguarantee|\breplacement/i, ShieldCheck],
    [/\brefund/i, ReceiptText],
    [
        /\bdo not\b|\bdon[’']t\b|\bnever\b|\bnot allowed\b|\bprohibit|\bviolat|\bterminat/i,
        Ban,
    ],
    [/\bactivation link\b|\blink\b/i, Link2],
    [/\bactivat|\bredeem|\bredemption|\bcode\b|\bkey\b/i, KeySquare],
    [/\binvit|\be-?mail\b/i, Mail],
    [/\bdevice|\bsign (in|out)\b|\blog ?(in|out)\b/i, MonitorSmartphone],
    [/\bprofile|\baccount|\bpassword|\bpin\b/i, UserRound],
    [/\bdeliver|\bpanel\b|\bseats?\b/i, PackageCheck],
    [
        /\bvalid|\bexpir|\brenew|\b\d+\s*(day|week|month|year)s?\b/i,
        CalendarClock,
    ],
];

/** The icon for one line of members-only terms; Info when nothing fits. */
export function termsIconFor(text: string): LucideIcon {
    return rules.find(([pattern]) => pattern.test(text))?.[1] ?? Info;
}
