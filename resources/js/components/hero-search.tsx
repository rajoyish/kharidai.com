import { gsap } from 'gsap';
import { ArrowRight, Mic, Search } from 'lucide-react';
import {
    useCallback,
    useEffect,
    useId,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
import type { FormEvent, RefObject } from 'react';
import { toast } from 'sonner';

import { cn } from '@/lib/utils';

type SpeechRecognitionErrorEvent = { error: string };

/** What to tell the shopper when the browser could not listen, by error code. */
const VOICE_ERRORS: Record<string, string> = {
    'not-allowed':
        'Microphone access is blocked. Allow it for this site in your browser’s address bar, then try again.',
    'service-not-allowed':
        'Voice search is turned off in this browser. Type your search instead.',
    'audio-capture': 'No microphone was found. Check that one is connected.',
    network:
        'Voice search needs an internet connection. Check yours and try again.',
    'no-speech': 'We didn’t hear anything. Tap the mic and speak again.',
    'language-not-supported':
        'Voice search does not support this language. Type your search instead.',
};

type SpeechRecognitionResultEvent = {
    results: ArrayLike<ArrayLike<{ transcript: string }>>;
};

type SpeechRecognitionInstance = {
    lang: string;
    interimResults: boolean;
    maxAlternatives: number;
    onresult: ((event: SpeechRecognitionResultEvent) => void) | null;
    onend: (() => void) | null;
    onerror: ((event: SpeechRecognitionErrorEvent) => void) | null;
    start: () => void;
    stop: () => void;
};

type SpeechRecognitionConstructor = new () => SpeechRecognitionInstance;

function speechRecognition(): SpeechRecognitionConstructor | null {
    if (typeof window === 'undefined') {
        return null;
    }

    const speechWindow = window as unknown as {
        SpeechRecognition?: SpeechRecognitionConstructor;
        webkitSpeechRecognition?: SpeechRecognitionConstructor;
    };

    return (
        speechWindow.SpeechRecognition ??
        speechWindow.webkitSpeechRecognition ??
        null
    );
}

const subscribeToNothing = () => () => {};

/**
 * One band of light, brand blue into brand green, fading out on both ends.
 * Spun behind the bar, it travels round the border and lights the glow.
 */
const LIGHT_BAND =
    'conic-gradient(from 0deg, transparent 0deg, var(--primary) 70deg, var(--accent) 130deg, transparent 200deg, transparent 360deg)';

/** How brightly the glow behind the bar shines at rest and while in use. */
const GLOW_IDLE_OPACITY = 0.28;
const GLOW_ACTIVE_OPACITY = 0.5;

/**
 * Spins the light bands round the bar, lets the glow breathe, and brightens
 * and quickens both while the bar is focused. With reduced motion nothing
 * moves: the glow stays still at its resting strength. Returns the switch
 * between resting and in use.
 */
function useTravellingGlow(
    formRef: RefObject<HTMLFormElement | null>,
    glowRef: RefObject<HTMLDivElement | null>,
): (isActive: boolean) => void {
    const focusRef = useRef<(isActive: boolean) => void>(() => {});

    useEffect(() => {
        const form = formRef.current;
        const glow = glowRef.current;

        if (!form || !glow) {
            return;
        }

        const media = gsap.matchMedia();

        media.add('(prefers-reduced-motion: no-preference)', () => {
            // Centred by the `translate` property, so GSAP's rotation adds to it.
            const bands = form.querySelectorAll('[data-light-band]');

            const spin = gsap.to(bands, {
                rotation: 360,
                duration: 7,
                ease: 'none',
                repeat: -1,
            });
            gsap.to(glow, {
                scale: 1.04,
                duration: 2.6,
                ease: 'sine.inOut',
                yoyo: true,
                repeat: -1,
            });

            focusRef.current = (isActive) => {
                gsap.to(glow, {
                    opacity: isActive ? GLOW_ACTIVE_OPACITY : GLOW_IDLE_OPACITY,
                    duration: 0.6,
                    ease: 'power2.out',
                    overwrite: 'auto',
                });
                gsap.to(spin, {
                    timeScale: isActive ? 2.2 : 1,
                    duration: 0.8,
                    ease: 'power2.out',
                });
            };

            return () => {
                focusRef.current = () => {};
            };
        });

        return () => media.revert();
    }, [formRef, glowRef]);

    return useCallback((isActive: boolean) => focusRef.current(isActive), []);
}

/** A square of light, wide enough to cover the bar at every angle as it spins. */
function LightBand() {
    return (
        <div
            data-light-band
            aria-hidden
            className="absolute top-1/2 left-1/2 aspect-square w-[160%] -translate-1/2"
            style={{ background: LIGHT_BAND }}
        />
    );
}

/**
 * The glowing search bar in the homepage hero. Submitting it, by Enter, the
 * arrow button or speaking into the microphone where the browser can
 * listen, hands the term to `onSearch`.
 *
 * `currentSearch` is the term the page is filtered by. The box starts from it
 * and follows it when the search changes elsewhere on the page, unless the
 * shopper has typed something else here since.
 */
export function HeroSearch({
    onSearch,
    currentSearch,
    className,
}: {
    onSearch: (term: string) => void;
    currentSearch: string;
    className?: string;
}) {
    const inputId = useId();
    const [term, setTerm] = useState(currentSearch);
    const [syncedSearch, setSyncedSearch] = useState(currentSearch);

    if (currentSearch !== syncedSearch) {
        setSyncedSearch(currentSearch);

        if (term === syncedSearch) {
            setTerm(currentSearch);
        }
    }

    const [isListening, setIsListening] = useState(false);
    const recognitionRef = useRef<SpeechRecognitionInstance | null>(null);
    const formRef = useRef<HTMLFormElement>(null);
    const glowRef = useRef<HTMLDivElement>(null);
    const setGlowActive = useTravellingGlow(formRef, glowRef);
    // Only the browser can listen, so the server render never shows the mic.
    const canListen = useSyncExternalStore(
        subscribeToNothing,
        () => speechRecognition() !== null,
        () => false,
    );

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        onSearch(term.trim());
    };

    const toggleListening = () => {
        if (isListening) {
            recognitionRef.current?.stop();

            return;
        }

        const Recognition = speechRecognition();

        if (Recognition === null) {
            return;
        }

        const recognition = new Recognition();
        recognition.lang = document.documentElement.lang || 'en';
        recognition.interimResults = false;
        recognition.maxAlternatives = 1;
        recognition.onresult = (event) => {
            const spoken = (event.results[0]?.[0]?.transcript ?? '').trim();

            if (spoken !== '') {
                setTerm(spoken);
                onSearch(spoken);
            }
        };
        recognition.onend = () => setIsListening(false);
        recognition.onerror = (event) => {
            setIsListening(false);

            // "aborted" is the shopper stopping it, which needs no message.
            if (event.error !== 'aborted') {
                toast.error(
                    VOICE_ERRORS[event.error] ??
                        'Voice search did not work. Type your search instead.',
                );
            }
        };
        recognitionRef.current = recognition;
        setIsListening(true);

        try {
            recognition.start();
        } catch {
            // Already listening in another tab or a moment ago; let it end first.
            setIsListening(false);
        }
    };

    return (
        <form
            ref={formRef}
            role="search"
            onSubmit={submit}
            onFocus={() => setGlowActive(true)}
            onBlur={(event) => {
                // Moving between the input and its buttons keeps the bar in use.
                if (!event.currentTarget.contains(event.relatedTarget)) {
                    setGlowActive(false);
                }
            }}
            className={cn('relative mx-auto w-full', className)}
        >
            {/* The glow: the same travelling light, blurred and kept faint. */}
            <div
                ref={glowRef}
                aria-hidden
                style={{ opacity: GLOW_IDLE_OPACITY }}
                className="pointer-events-none absolute -inset-2 overflow-hidden rounded-[1.75rem] blur-2xl"
            >
                <LightBand />
            </div>

            {/* The border: a faint brand gradient, with the light travelling over it. */}
            <div className="relative overflow-hidden rounded-2xl bg-linear-to-r from-primary/35 to-accent/35 p-0.5">
                <LightBand />
                <div className="relative flex items-center gap-3 rounded-[calc(var(--radius-2xl)-2px)] bg-card px-4 py-2 sm:gap-4 sm:px-6">
                    <label htmlFor={inputId} className="shrink-0">
                        <span className="sr-only">Search products</span>
                        <Search
                            aria-hidden
                            className="size-6 text-muted-foreground sm:size-7"
                        />
                    </label>
                    <input
                        id={inputId}
                        type="search"
                        enterKeyHint="search"
                        autoComplete="off"
                        value={term}
                        onChange={(event) => setTerm(event.target.value)}
                        placeholder={
                            isListening ? 'Listening…' : 'Start your search'
                        }
                        className="h-12 min-w-0 flex-1 bg-transparent text-lg text-foreground outline-none placeholder:text-muted-foreground sm:h-14 sm:text-xl [&::-webkit-search-cancel-button]:hidden"
                    />
                    {canListen && (
                        <button
                            type="button"
                            onClick={toggleListening}
                            aria-pressed={isListening}
                            aria-label={
                                isListening
                                    ? 'Stop voice search'
                                    : 'Search by voice'
                            }
                            className={cn(
                                'flex size-10 shrink-0 items-center justify-center rounded-full text-primary-text transition-colors hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                isListening &&
                                    'bg-primary/15 motion-safe:animate-pulse',
                            )}
                        >
                            <Mic aria-hidden className="size-6" />
                        </button>
                    )}
                    <button
                        type="submit"
                        aria-label="Search"
                        className="group/submit flex size-10 shrink-0 items-center justify-center rounded-full text-accent-strong transition-colors hover:bg-accent/15 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <ArrowRight
                            aria-hidden
                            className="size-6 transition-transform group-hover/submit:translate-x-0.5"
                        />
                    </button>
                </div>
            </div>
        </form>
    );
}
