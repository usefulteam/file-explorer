import type { LucideIcon } from "@lucide/solid";
import {
	Clipboard,
	CloudUpload,
	Copy,
	Ellipsis,
	FileText,
	FolderPlus,
	Info,
	Menu,
	Plus,
	Scissors,
	SquareCheck,
	Trash2,
} from "@lucide/solid";
import type { JSX } from "@solidjs/web";
import { createSignal, dynamicComponent, Show } from "solid-js";
import { config } from "~/services/config";
import type { SortField, SortOrder, ViewMode } from "~/types/explorer";
import { pickFiles } from "~/utils/dom";
import MobileOverflowSheet from "./toolbar/MobileOverflowSheet";
import SortDropdown from "./toolbar/SortDropdown";
import ThemeToggle from "./toolbar/ThemeToggle";
import ToolbarButton from "./toolbar/ToolbarButton";
import ToolbarSeparator from "./toolbar/ToolbarSeparator";
import ViewModeSwitch from "./toolbar/ViewModeSwitch";
import { __ } from "~/services/i18n";

interface ToolbarProps {
	/** Desktop command bar (top) or mobile tab bar (bottom). */
	variant: "desktop" | "mobile";
	/** Whether items can be created in the current location. */
	canCreate: boolean;
	onNewFolder: () => void;
	onNewFile: () => void;
	onUpload: (files: FileList) => void;
	viewMode: ViewMode;
	onViewModeChange: (mode: ViewMode) => void;
	sortField: SortField | null;
	sortOrder: SortOrder;
	onSortChange: (field: SortField) => void;
	onOrderChange: (order: SortOrder) => void;
	selectedCount: number;
	onMobileMenuToggle: () => void;
	onCopy: () => void;
	onCut: () => void;
	onPaste: () => void;
	onDelete: () => void;
	canPaste: boolean;
	isPreviewOpen: boolean;
	onTogglePreview: () => void;
	isSelectMode: boolean;
	onToggleSelectMode: () => void;
}

function MobileTab(props: {
	icon: LucideIcon;
	label: string;
	title: string;
	onClick: () => void;
	tone?: "accent" | "active" | "muted";
	children?: JSX.Element;
}) {
	const toneClass = () => {
		switch (props.tone) {
			case "accent":
				return "text-accent font-semibold";
			case "active":
				return "text-accent bg-item-selected font-semibold";
			default:
				return "text-secondary hover:text-primary";
		}
	};
	const Icon = dynamicComponent(() => props.icon);

	return (
		<button
			type="button"
			onClick={() => props.onClick()}
			class={`relative flex min-w-13 flex-col items-center justify-center rounded-lg px-2 py-1.5 transition-all active:scale-95 ${toneClass()}`}
			title={props.title}
		>
			<Icon class="h-5 w-5" />
			<span class="mt-0.5 text-[10px] font-medium">{props.label}</span>
			{props.children}
		</button>
	);
}

export default function Toolbar(props: ToolbarProps) {
	const [isOverflowOpen, setIsOverflowOpen] = createSignal(false);

	return (
		<Show
			when={props.variant === "mobile"}
			fallback={
				<div
					data-component="Toolbar"
					class="flex items-center gap-1 border-b border-base-border bg-toolbar px-3 py-2 md:gap-2"
				>
					<Show when={props.canCreate}>
						<ToolbarButton
							icon={FolderPlus}
							iconClass="text-accent"
							label={__("New Folder")}
							onClick={props.onNewFolder}
						/>
						<ToolbarButton
							icon={FileText}
							iconClass="text-accent"
							label={__("New File")}
							onClick={props.onNewFile}
						/>
						<ToolbarButton
							icon={CloudUpload}
							iconClass="text-accent"
							label={__("Upload")}
							onClick={() => pickFiles(props.onUpload)}
						/>
						<ToolbarSeparator />
					</Show>
					<div class="flex items-center gap-0.5">
						<ToolbarButton
							icon={Scissors}
							disabled={props.selectedCount === 0 || !config.can.write}
							onClick={props.onCut}
							title={__("Cut")}
						/>
						<ToolbarButton
							icon={Copy}
							disabled={props.selectedCount === 0 || !config.can.write}
							onClick={props.onCopy}
							title={__("Copy")}
						/>
						<ToolbarButton
							icon={Clipboard}
							disabled={!props.canPaste}
							onClick={props.onPaste}
							title={__("Paste")}
						/>
						<ToolbarButton
							icon={Trash2}
							iconClass="text-red-500"
							disabled={props.selectedCount === 0 || !config.can.delete}
							onClick={props.onDelete}
							title={__("Delete")}
							danger
						/>
					</div>

					<ToolbarSeparator />

					<SortDropdown
						sortField={props.sortField}
						sortOrder={props.sortOrder}
						onSortChange={props.onSortChange}
						onOrderChange={props.onOrderChange}
					/>

					<div class="flex-1" />

					<ThemeToggle />

					<div class="ml-1">
						<ViewModeSwitch
							viewMode={props.viewMode}
							onViewModeChange={props.onViewModeChange}
						/>
					</div>
				</div>
			}
		>
			<div
				data-component="Toolbar"
				class="flex min-h-13.5 items-center justify-between bg-toolbar px-2 py-1 pb-safe select-none"
			>
				<MobileTab
					icon={Menu}
					label={__("Folders")}
					title={__("Folders")}
					onClick={props.onMobileMenuToggle}
				/>

				<Show when={props.canCreate}>
					<MobileTab
						icon={Plus}
						label={__("New")}
						title={__("New Folder")}
						tone="accent"
						onClick={props.onNewFolder}
					/>
				</Show>

				<MobileTab
					icon={SquareCheck}
					label={__("Select")}
					title={__("Multi-Select Mode")}
					tone={props.isSelectMode ? "active" : "muted"}
					onClick={props.onToggleSelectMode}
				>
					<Show when={props.selectedCount > 0}>
						<span class="absolute top-1 right-2 min-w-4 rounded-full bg-accent px-1 text-center text-[9px] font-bold text-accent-text">
							{props.selectedCount}
						</span>
					</Show>
				</MobileTab>

				{/* Smart action: Paste when the clipboard has items, otherwise Details. */}
				<Show
					when={props.canPaste}
					fallback={
						<MobileTab
							icon={Info}
							label={__("Details")}
							title={__("Details & Properties")}
							tone={props.isPreviewOpen ? "active" : "muted"}
							onClick={props.onTogglePreview}
						/>
					}
				>
					<MobileTab
						icon={Clipboard}
						label={__("Paste")}
						title={__("Paste clipboard item")}
						tone="accent"
						onClick={props.onPaste}
					/>
				</Show>

				<MobileTab
					icon={Ellipsis}
					label={__("More")}
					title={__("More actions")}
					onClick={() => setIsOverflowOpen(true)}
				>
					<Show when={props.selectedCount > 0}>
						<span class="absolute top-1.5 right-3 h-2 w-2 rounded-full bg-accent" />
					</Show>
				</MobileTab>
			</div>

			<MobileOverflowSheet
				isOpen={isOverflowOpen()}
				onClose={() => setIsOverflowOpen(false)}
				selectedCount={props.selectedCount}
				onCut={props.onCut}
				onCopy={props.onCopy}
				onPaste={props.onPaste}
				canPaste={props.canPaste}
				onDelete={props.onDelete}
				canCreate={props.canCreate}
				onNewFile={props.onNewFile}
				onNewFolder={props.onNewFolder}
				onUpload={props.onUpload}
				isSelectMode={props.isSelectMode}
				onToggleSelectMode={props.onToggleSelectMode}
				viewMode={props.viewMode}
				onViewModeChange={props.onViewModeChange}
				sortField={props.sortField}
				sortOrder={props.sortOrder}
				onSortChange={props.onSortChange}
				onOrderChange={props.onOrderChange}
			/>
		</Show>
	);
}
