import { Info, TriangleAlert } from "@lucide/solid";
import { Show } from "solid-js";
import { createEscapeKey } from "~/primitives/create-escape-key";
import { createFocusReturn } from "~/primitives/create-focus-return";
import { __ } from "~/services/i18n";

/** A question to the user. */
export interface ConfirmRequest {
	title: string;
	message: string;
	confirmLabel: string;
	action: () => void;
}

interface ConfirmModalProps {
	isOpen: boolean;
	title: string;
	message: string;
	confirmLabel?: string;
	cancelLabel?: string;
	danger?: boolean;
	onConfirm: () => void;
	onCancel: () => void;
}

export default function ConfirmModal(props: ConfirmModalProps) {
	return (
		<Show when={props.isOpen}>
			<OpenConfirmModal {...props} />
		</Show>
	);
}

function OpenConfirmModal(props: ConfirmModalProps) {
	let cancelButton: HTMLButtonElement | undefined;
	createEscapeKey(() => props.onCancel());
	// Focus the safe choice, so Enter can't confirm a deletion by accident.
	createFocusReturn(() => cancelButton);

	return (
		<div
			data-component="ConfirmModal"
			class="fixed inset-0 z-50 flex animate-in items-center justify-center bg-black/60 p-4 backdrop-blur-xs duration-150 fade-in"
			onClick={() => props.onCancel()}
		>
			<div
				class="w-full max-w-sm animate-in overflow-hidden rounded-xl border border-base-border bg-main p-5 shadow-2xl duration-150 zoom-in-95"
				onClick={(e) => e.stopPropagation()}
				role="alertdialog"
				aria-modal="true"
				aria-label={props.title}
			>
				<div class="mb-4 flex items-start gap-3.5">
					<div
						class={`shrink-0 rounded-lg p-2.5 ${
							props.danger
								? "bg-red-500/15 text-red-500"
								: "bg-accent/15 text-accent"
						}`}
					>
						<Show when={props.danger} fallback={<Info class="h-5 w-5" />}>
							<TriangleAlert class="h-5 w-5" />
						</Show>
					</div>
					<div class="min-w-0">
						<h3 class="text-base font-semibold text-primary">{props.title}</h3>
						<p class="mt-1 line-clamp-6 text-xs leading-relaxed wrap-anywhere text-secondary sm:text-sm">
							{props.message}
						</p>
					</div>
				</div>

				<div class="flex items-center justify-end gap-2 border-t border-base-border pt-2">
					<button
						ref={cancelButton}
						type="button"
						onClick={() => props.onCancel()}
						class="min-h-10 rounded-lg px-3.5 py-2 text-xs font-medium text-secondary transition-colors hover:bg-item-hover hover:text-primary sm:text-sm"
					>
						{props.cancelLabel ?? __("Cancel")}
					</button>
					<button
						type="button"
						onClick={() => props.onConfirm()}
						class={`min-h-10 rounded-lg px-4 py-2 text-xs font-medium shadow-xs transition-colors active:scale-95 sm:text-sm ${
							props.danger
								? "bg-red-600 text-white hover:bg-red-700"
								: "bg-accent text-accent-text hover:bg-accent-hover"
						}`}
					>
						{props.confirmLabel ?? __("Confirm")}
					</button>
				</div>
			</div>
		</div>
	);
}
