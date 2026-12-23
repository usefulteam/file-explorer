import { CircleAlert, Info, X } from "@lucide/solid";
import { For, Show } from "solid-js";
import { dismissToast, toasts } from "~/services/notify";
import { __ } from "~/services/i18n";

export default function Toaster() {
	return (
		<div
			data-component="Toaster"
			class="pointer-events-none fixed inset-x-0 bottom-20 z-70 flex flex-col items-center gap-2 px-4 md:right-4 md:bottom-4 md:left-auto md:items-end"
			aria-live="polite"
		>
			<For each={toasts()}>
				{(toast) => (
					<div
						role={toast.kind === "error" ? "alert" : "status"}
						class={`slide-in-from-bottom-2 pointer-events-auto flex w-full max-w-sm animate-in items-start gap-2.5 rounded-lg border px-3.5 py-2.5 text-sm shadow-xl duration-200 fade-in ${
							toast.kind === "error"
								? "border-red-500/30 bg-main text-primary"
								: "border-base-border bg-main text-primary"
						}`}
					>
						<Show
							when={toast.kind === "error"}
							fallback={<Info class="mt-0.5 h-4 w-4 shrink-0 text-accent" />}
						>
							<CircleAlert class="mt-0.5 h-4 w-4 shrink-0 text-red-500" />
						</Show>
						<span class="line-clamp-4 min-w-0 flex-1 wrap-anywhere">
							{toast.message}
						</span>
						<button
							type="button"
							onClick={() => dismissToast(toast.id)}
							class="-mr-1 rounded p-0.5 text-secondary hover:bg-item-hover"
							title={__("Dismiss")}
						>
							<X class="h-3.5 w-3.5" />
						</button>
					</div>
				)}
			</For>
		</div>
	);
}
