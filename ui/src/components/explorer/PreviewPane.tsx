import { X } from "@lucide/solid";
import { Show } from "solid-js";
import type { FileSystemItem } from "~/types/explorer";
import PreviewContent from "./preview-pane/PreviewContent";
import { __ } from "~/services/i18n";

interface PreviewPaneProps {
	isOpen: boolean;
	item: FileSystemItem | null;
	selectedCount: number;
	onClose: () => void;
	onItemChanged: () => void;
}

export default function PreviewPane(props: PreviewPaneProps) {
	return (
		<Show when={props.isOpen}>
			<aside
				data-component="PreviewPane"
				class="fixed top-0 right-0 bottom-0 z-40 flex h-full w-full max-w-xs shrink-0 animate-in flex-col border-l border-base-border bg-main shadow-2xl duration-200 slide-in-from-right sm:w-80 sm:max-w-sm md:static md:shadow-none"
			>
				<div class="flex items-center justify-between border-b border-base-border px-4 py-3">
					<span class="text-sm font-semibold text-primary">
						{__("Details")}
					</span>
					<button
						type="button"
						onClick={() => props.onClose()}
						class="rounded-full p-1 text-secondary transition-colors hover:bg-item-hover"
						title={__("Close details pane")}
					>
						<X class="h-4 w-4" />
					</button>
				</div>

				<div class="flex-1 custom-scrollbar overflow-y-auto p-4">
					<PreviewContent
						item={props.item}
						selectedCount={props.selectedCount}
						onItemChanged={props.onItemChanged}
					/>
				</div>
			</aside>
		</Show>
	);
}
