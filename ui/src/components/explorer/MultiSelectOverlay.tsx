import type { LucideIcon } from "@lucide/solid";
import { Copy, Link, Scissors, SquareCheck, Trash2, X } from "@lucide/solid";
import { For, Show } from "solid-js";
import { config } from "~/services/config";
import { __ } from "~/services/i18n";

interface MultiSelectOverlayProps {
	selectedCount: number;
	onClear: () => void;
	onCopy: () => void;
	onCut: () => void;
	onDelete: () => void;
	onCopyPaths: () => void;
	onSelectAll?: () => void;
}

export default function MultiSelectOverlay(props: MultiSelectOverlayProps) {
	const actions = (): {
		label: string;
		title: string;
		icon: LucideIcon;
		action: () => void;
		danger?: boolean;
	}[] => [
		...(props.onSelectAll
			? [
					{
						label: __("All"),
						title: __("Select All"),
						icon: SquareCheck,
						action: props.onSelectAll,
					},
				]
			: []),
		...(config.can.write
			? [
					{
						label: __("Cut"),
						title: __("Cut"),
						icon: Scissors,
						action: props.onCut,
					},
					{
						label: __("Copy"),
						title: __("Copy"),
						icon: Copy,
						action: props.onCopy,
					},
				]
			: []),
		// Browsers only offer the clipboard on HTTPS (and localhost).
		...(window.isSecureContext
			? [
					{
						label: __("Paths"),
						title: __("Copy Paths"),
						icon: Link,
						action: props.onCopyPaths,
					},
				]
			: []),
		...(config.can.delete
			? [
					{
						label: __("Delete"),
						title: __("Delete"),
						icon: Trash2,
						action: props.onDelete,
						danger: true,
					},
				]
			: []),
	];

	return (
		<Show when={props.selectedCount > 1}>
			<div
				data-component="MultiSelectOverlay"
				class="fixed bottom-16 left-1/2 z-40 max-w-[92vw] -translate-x-1/2 animate-in duration-200 slide-in-from-bottom-6 md:bottom-8"
			>
				<div class="flex items-center gap-3 rounded-full border border-base-border bg-main px-4 py-2.5 shadow-2xl backdrop-blur-md sm:gap-6 sm:px-6 sm:py-3">
					<div class="flex items-center gap-2 border-r border-base-border pr-3 sm:gap-3 sm:pr-4">
						<span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-bold text-accent-text sm:h-6 sm:w-6">
							{props.selectedCount}
						</span>
						<span class="hidden text-xs font-medium text-primary xs:inline sm:text-sm">
							{__("Selected")}
						</span>
						<button
							type="button"
							onClick={() => props.onClear()}
							class="rounded-full p-1 text-secondary transition-colors hover:bg-item-hover"
							title={__("Clear Selection")}
						>
							<X class="h-3.5 w-3.5 sm:h-4 sm:w-4" />
						</button>
					</div>

					<div class="flex items-center gap-3 sm:gap-4">
						<For each={actions()}>
							{(op) => (
								<button
									type="button"
									onClick={() => op.action()}
									class={`group flex flex-col items-center gap-0.5 transition-colors ${
										op.danger
											? "text-red-500 hover:text-red-700"
											: "text-primary hover:text-accent"
									}`}
									title={op.title}
								>
									<op.icon class="h-4 w-4 transition-transform group-hover:scale-110 sm:h-5 sm:w-5" />
									<span class="text-[9px] font-medium sm:text-[10px]">
										{op.label}
									</span>
								</button>
							)}
						</For>
					</div>
				</div>
			</div>
		</Show>
	);
}
