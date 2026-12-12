import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import type { FlashToast } from '@/types/ui';

export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const data = flash?.toast as FlashToast | undefined;

            if (!data) {
                return;
            }

            const { action } = data;

            toast[data.type](data.message, {
                ...(data.persist
                    ? { duration: Infinity, closeButton: true }
                    : {}),
                // A linked toast stays a little longer so there is time to click.
                ...(action
                    ? {
                          duration: data.persist ? Infinity : 8000,
                          action: {
                              label: action.label,
                              onClick: () => router.visit(action.url),
                          },
                      }
                    : {}),
            });
        });
    }, []);
}
