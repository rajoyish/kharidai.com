import { Progress as ProgressPrimitive } from "radix-ui"
import * as React from "react"

import { cn } from "@/lib/utils"

/**
 * shadcn/ui Progress. Pass `value={null}` for an indeterminate bar: work is
 * happening but there is no honest percentage to show.
 */
function Progress({
  className,
  value,
  ...props
}: React.ComponentProps<typeof ProgressPrimitive.Root>) {
  const isIndeterminate = value === null || value === undefined

  return (
    <ProgressPrimitive.Root
      data-slot="progress"
      className={cn(
        "relative h-2 w-full overflow-hidden rounded-full bg-primary/15",
        className
      )}
      value={value}
      {...props}
    >
      <ProgressPrimitive.Indicator
        data-slot="progress-indicator"
        className={cn(
          "h-full rounded-full bg-primary",
          isIndeterminate
            ? "animate-progress-indeterminate w-1/3 motion-reduce:animate-none"
            : "w-full transition-transform duration-700 ease-out"
        )}
        style={
          isIndeterminate
            ? undefined
            : { transform: `translateX(-${100 - Math.min(100, Math.max(0, value))}%)` }
        }
      />
    </ProgressPrimitive.Root>
  )
}

export { Progress }
