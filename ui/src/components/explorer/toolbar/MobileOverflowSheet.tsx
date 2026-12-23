import type { LucideIcon } from "@lucide/solid";
import {
	ArrowUpDown,
	Check,
	Clipboard,
	CloudUpload,
	Copy,
	FilePlus,
	FolderPlus,
	Scissors,
	SquareCheck,
	Trash2,
	X,
} from "@lucide/solid";
import { For, Show } from "solid-js";
import { config } from "~/services/config";
import type { SortField, SortOrder, ViewMode } from "~/types/explorer";
import { pickFiles } from "~/utils/dom";
import { SORT_FIELDS } from "./SortDropdown";
import ThemeToggle from "./ThemeToggle";
import { VIEW_MODES } from "./ViewModeSwitch";
import { __ } from "~/services/i18n";

interface MobileOverflowSheetProps {
	isOpen: boolean;
	onClose: () => void;
	selectedCount: number;
	onCut: () => void;
	onCopy: () => void;
	onPaste: () => void;
	canPaste: boolean;
	onDelete: () => void;
	canCreate: boolean;
	onNewFile: () => void;
	onNewFolder: () => void;
	onUpload: (files: FileList) => void;
	isSelectMode: boolean;
	onToggleSelectMode: () => void;
	viewMode: ViewMode;
	onViewModeChange: (mode: ViewMode) => void;
	sortField: SortField | null;
	sortOrder: SortOrder;
	onSortChange: (field: SortField) => void;
	onOrderChange: (order: SortOrder) => void;
}

const SECTION_LABEL =
	"text-secondary mb-2 text-xs font-semibold tracking-wider uppercase";
const CREATE_CLASS =
	"flex items-center justify-center gap-2 rounded-lg border border-base-border bg-toolbar px-3 py-2.5 text-xs font-medium text-primary hover:bg-item-hover";
const CHOICE_CLASS = (active: boolean) =>
	active
		? "border-accent bg-item-selected text-accent font-semibold"
		: "border-base-border bg-toolbar text-primary hover:bg-item-hover";

export default function MobileOverflowSheet(props: MobileOverflowSheetProps) {
	const run = (action: () => void) => () => {
		action();
		props.onClose();
	};

	const editActions = (): {
		label: string;
		icon: LucideIcon;
		enabled: boolean;
		danger?: boolean;
		action: () => void;
	}[] => [
		{
			label: __("Cut"),
			icon: Scissors,
			enabled: props.selectedCount > 0 && config.can.write,
			action: props.onCut,
		},
		{
			label: __("Copy"),
			icon: Copy,
			enabled: props.selectedCount > 0 && config.can.write,
			action: props.onCopy,
		},
		{
			label: __("Paste"),
			icon: Clipboard,
			enabled: props.canPaste,
			action: props.onPaste,
		},
		{
			label: __("Delete"),
			icon: Trash2,
			enabled: props.selectedCount > 0 && config.can.delete,
			danger: true,
			action: props.onDelete,
		},
	];

	return (
		<Show when={props.isOpen}>
			<div
				data-component="MobileOverflowSheet"
				class="fixed inset-0 z-50 flex animate-in flex-col justify-end bg-black/60 backdrop-blur-xs duration-150 fade-in"
				onClick={() => props.onClose()}
			>
				<div
					class="max-h-[85vh] animate-in overflow-y-auto rounded-t-2xl border-t border-base-border bg-main p-4 pb-safe shadow-2xl duration-200 slide-in-from-bottom"
					onClick={(e) => e.stopPropagation()}
				>
					{/* Grab handle */}
					<div class="mx-auto mb-3 h-1 w-10 rounded-full bg-base-border" />

					{/* Header */}
					<div class="mb-3 flex items-center justify-between border-b border-base-border pb-3">
						<div class="flex items-center gap-2">
							<span class="text-sm font-semibold text-primary">
								{__("Actions and View")}
							</span>
							<Show when={props.selectedCount > 0}>
								<span class="rounded-full bg-item-selected px-2 py-0.5 text-xs font-medium text-accent">
									{__("%d selected", props.selectedCount)}
								</span>
							</Show>
						</div>
						<button
							type="button"
							onClick={() => props.onClose()}
							class="rounded-full p-1 text-secondary hover:bg-item-hover"
							title={__("Close")}
						>
							<X class="h-5 w-5" />
						</button>
					</div>

					{/* Multi-select mode toggle */}
					<div class="mb-4">
						<button
							type="button"
							onClick={() => props.onToggleSelectMode()}
							class={`flex w-full items-center justify-between rounded-xl border px-3.5 py-2.5 text-xs font-semibold transition-all ${CHOICE_CLASS(props.isSelectMode)}`}
						>
							<div class="flex items-center gap-2.5">
								<SquareCheck class="h-4 w-4 text-accent" />
								<span>{__("Multi-Select Touch Mode")}</span>
							</div>
							<span
								class={`rounded-full px-2 py-0.5 text-[10px] font-bold tracking-wider uppercase ${
									props.isSelectMode
										? "bg-accent text-accent-text"
										: "bg-base-border text-secondary"
								}`}
							>
								{props.isSelectMode ? __("On") : __("Off")}
							</span>
						</button>
					</div>

					{/* Create */}
					<Show when={props.canCreate}>
						<div class="mb-4">
							<div class={SECTION_LABEL}>{__("Create New")}</div>
							<div class="grid grid-cols-3 gap-2">
								<button
									type="button"
									onClick={run(props.onNewFolder)}
									class={CREATE_CLASS}
								>
									<FolderPlus class="h-4 w-4 text-accent" />
									<span>{__("Folder")}</span>
								</button>
								<button
									type="button"
									onClick={run(props.onNewFile)}
									class={CREATE_CLASS}
								>
									<FilePlus class="h-4 w-4 text-accent" />
									<span>{__("Text File")}</span>
								</button>
								<button
									type="button"
									onClick={run(() => pickFiles(props.onUpload))}
									class={CREATE_CLASS}
								>
									<CloudUpload class="h-4 w-4 text-accent" />
									<span>{__("Upload")}</span>
								</button>
							</div>
						</div>
					</Show>

					{/* Edit operations */}
					<div class="mb-4">
						<div class={SECTION_LABEL}>{__("Edit Operations")}</div>
						<div class="grid grid-cols-4 gap-2">
							<For each={editActions()}>
								{(op) => (
									<button
										type="button"
										onClick={run(op.action)}
										disabled={!op.enabled}
										class={`flex items-center justify-center gap-1.5 rounded-lg border border-base-border px-2 py-2.5 text-xs font-medium ${
											!op.enabled
												? "cursor-not-allowed text-secondary opacity-40"
												: op.danger
													? "border-red-500/20 bg-toolbar text-red-500 hover:bg-red-500/10"
													: "bg-toolbar text-primary hover:bg-item-hover"
										}`}
									>
										<op.icon class="h-3.5 w-3.5" />
										<span>{op.label}</span>
									</button>
								)}
							</For>
						</div>
					</div>

					{/* View mode */}
					<div class="mb-4">
						<div class={SECTION_LABEL}>{__("Layout View")}</div>
						<div class="grid grid-cols-3 gap-2">
							<For each={VIEW_MODES}>
								{({ mode, label, icon: Icon }) => (
									<button
										type="button"
										onClick={run(() => props.onViewModeChange(mode))}
										class={`flex items-center justify-center gap-2 rounded-lg border px-3 py-2.5 text-xs font-medium transition-colors ${CHOICE_CLASS(props.viewMode === mode)}`}
									>
										<Icon class="h-4 w-4" />
										<span>{label}</span>
									</button>
								)}
							</For>
						</div>
					</div>

					{/* Sort */}
					<div class="mb-4">
						<div class="mb-2 flex items-center justify-between">
							<span class="text-xs font-semibold tracking-wider text-secondary uppercase">
								{__("Sort Order")}
							</span>
							<button
								type="button"
								onClick={() =>
									props.onOrderChange(
										props.sortOrder === "asc" ? "desc" : "asc",
									)
								}
								class="flex items-center gap-1 text-xs font-medium text-accent hover:underline"
							>
								<ArrowUpDown class="h-3.5 w-3.5" />
								<span>
									{props.sortOrder === "asc"
										? __("Ascending")
										: __("Descending")}
								</span>
							</button>
						</div>
						<div class="grid grid-cols-2 gap-2">
							<For each={SORT_FIELDS}>
								{({ field, label }) => (
									<button
										type="button"
										onClick={() => props.onSortChange(field)}
										class={`flex items-center justify-between rounded-lg border px-3 py-2 text-xs transition-colors ${CHOICE_CLASS(props.sortField === field)}`}
									>
										<span>{label}</span>
										<Show when={props.sortField === field}>
											<Check class="h-3.5 w-3.5 text-accent" />
										</Show>
									</button>
								)}
							</For>
						</div>
					</div>

					{/* Appearance */}
					<div class="flex items-center justify-between border-t border-base-border pt-3">
						<span class="text-xs font-semibold tracking-wider text-secondary uppercase">
							{__("Appearance")}
						</span>
						<ThemeToggle compact />
					</div>
				</div>
			</div>
		</Show>
	);
}
