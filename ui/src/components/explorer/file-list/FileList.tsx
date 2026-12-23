import { CloudUpload } from "@lucide/solid";
import { createMemo, createSignal, For, Show } from "solid-js";
import { createDragAndDrop } from "~/primitives/create-drag-and-drop";
import { hasFiles } from "~/primitives/create-drop-guard";
import { createSelectionBox } from "~/primitives/create-selection-box";
import type { SelectFn } from "~/primitives/create-selection";
import {
	FileType,
	type FileSystemItem,
	type SortField,
	type SortOrder,
	type ViewMode,
} from "~/types/explorer";
import { typeLabel } from "~/utils/file-type";
import { formatDateShort, formatSize } from "~/utils/format";
import FileIcon from "../FileIcon";
import FileName from "../FileName";
import DragGhost from "./DragGhost";
import FileItem from "./FileItem";
import FileListHeader, { DETAILS_COLUMNS } from "./FileListHeader";
import RenameInput from "./RenameInput";
import { __ } from "~/services/i18n";

export interface FileListProps {
	items: FileSystemItem[];
	viewMode: ViewMode;
	/** Null if the items are in an order of their own. */
	sortField: SortField | null;
	sortOrder: SortOrder;
	onSortChange: (field: SortField) => void;
	selectedIds: string[];
	lastFocusedId: string | null;
	onSelect: SelectFn;
	onOpen: (item: FileSystemItem) => void;
	onContextMenu: (id: string | null, x: number, y: number) => void;
	/** The folder is being opened: nothing to show yet. */
	isOpening: boolean;
	/** The shown items are being changed or loaded again. */
	isBusy: boolean;
	/** What a long operation is doing. */
	progress: string | null;
	/** Why the folder could not be loaded. */
	error: string | null;
	onRetry: () => void;
	renamingId: string | null;
	onRename: (id: string, newName: string) => void;
	onRenameCancel: () => void;
	cutItemIds: string[];
	/** Whether items can be dragged onto folders. */
	canMove: boolean;
	onMove: (sourceIds: string[], targetId: string) => void;
	/** Whether files can be dropped here. */
	canUpload: boolean;
	onUpload: (files: FileList) => void;
	searchQuery: string;
	isSelectMode: boolean;
}

const CONTAINER_CLASS: Record<ViewMode, string> = {
	// Columns sized to the tile's content, not the viewport: wide screens get
	// more columns instead of wider tiles (which inflated gaps and selection).
	grid: "grid grid-cols-[repeat(auto-fill,minmax(6.5rem,1fr))] gap-2 p-3 sm:p-4",
	list: "flex flex-col gap-1 p-2",
	// Same inset as list mode; rows sit closer together since it's a table.
	details: "flex flex-col gap-0.5 p-2",
};

// List and details share horizontal geometry (inset, icon gap); details is denser vertically.
const ITEM_CLASS: Record<ViewMode, string> = {
	grid: "flex min-h-[112px] flex-col items-center p-2.5",
	list: "flex min-h-[44px] items-center gap-3 p-2.5 text-sm",
	details: `${DETAILS_COLUMNS} min-h-[40px] items-center px-2.5 py-2 text-sm`,
};

export default function FileList(props: FileListProps) {
	let containerRef: HTMLDivElement | undefined;
	const [isDraggingOver, setIsDraggingOver] = createSignal(false);

	const { handlePointerDown, selectionBox } = createSelectionBox(
		() => containerRef,
		() => props.selectedIds,
		(ids, mode) => props.onSelect(ids, mode),
	);
	const { dragState, handleDragStart } = createDragAndDrop(
		() => props.items,
		() => props.selectedIds,
		(id) => props.onSelect(id, "set"),
		(sourceIds, targetId) => props.onMove(sourceIds, targetId),
	);

	const openBackgroundMenu = (e: MouseEvent) => {
		e.preventDefault();
		props.onContextMenu(null, e.clientX, e.clientY);
	};

	const selected = createMemo(() => new Set(props.selectedIds));
	const cutIds = createMemo(() => new Set(props.cutItemIds));

	const isGrid = () => props.viewMode === "grid";

	return (
		<Show
			when={!props.isOpening && !props.error}
			fallback={
				<div
					data-component="FileList"
					class="flex flex-1 flex-col items-center justify-center gap-4 bg-main p-8 text-center text-sm text-secondary"
				>
					<Show
						when={!props.isOpening}
						fallback={
							<>
								<div class="h-8 w-8 animate-spin rounded-full border-[3px] border-accent/20 border-t-accent" />
								<p role="status">{props.progress}</p>
							</>
						}
					>
						<p role="alert" class="max-w-sm">
							{props.error}
						</p>
						<button
							type="button"
							onClick={() => props.onRetry()}
							class="min-h-9 rounded-lg bg-accent px-4 text-xs font-medium text-accent-text hover:bg-accent-hover"
						>
							{__("Try again")}
						</button>
					</Show>
				</div>
			}
		>
			<div
				data-component="FileList"
				class="relative flex h-full flex-1 flex-col overflow-hidden bg-main outline-none select-none"
				onDragOver={(e) => {
					e.preventDefault();
					if (props.canUpload && hasFiles(e)) setIsDraggingOver(true);
				}}
				onDragLeave={(e) => {
					if (!e.currentTarget.contains(e.relatedTarget as Node | null))
						setIsDraggingOver(false);
				}}
				onDrop={(e) => {
					e.preventDefault();
					setIsDraggingOver(false);
					const files = e.dataTransfer?.files;
					if (files?.length) props.onUpload(files);
				}}
				tabindex={-1}
			>
				<Show when={isDraggingOver()}>
					<div class="pointer-events-none absolute inset-0 z-60 m-4 flex animate-in items-center justify-center rounded-xl border-4 border-dashed border-accent/50 bg-accent/10 backdrop-blur-xs duration-200 fade-in">
						<div class="flex flex-col items-center gap-4 text-accent">
							<CloudUpload class="h-16 w-16 animate-bounce" />
							<span class="text-xl font-bold">{__("Drop here to upload")}</span>
						</div>
					</div>
				</Show>

				<Show when={props.isBusy}>
					<div class="absolute inset-x-0 top-0 z-30 h-0.5 animate-pulse bg-accent" />
				</Show>
				<Show when={props.progress}>
					<p
						role="status"
						class="absolute bottom-4 left-1/2 z-30 -translate-x-1/2 rounded-full border border-base-border bg-main px-4 py-2 text-xs font-medium text-primary shadow-xl"
					>
						{props.progress}
					</p>
				</Show>

				<Show
					when={props.items.length > 0}
					fallback={
						<div
							class="flex h-full flex-1 flex-col items-center justify-center p-8 text-center text-secondary"
							onPointerDown={handlePointerDown}
							onContextMenu={openBackgroundMenu}
						>
							<div class="mb-4 text-6xl opacity-20">📂</div>
							<p class="mb-6 max-w-xs text-sm">
								{props.searchQuery.trim()
									? __(
											'Nothing in this folder matches "%s".',
											props.searchQuery.trim(),
										)
									: props.canUpload
										? __(
												"This folder is empty. Drop files here or right-click to create something.",
											)
										: __("Nothing here yet.")}
							</p>
						</div>
					}
				>
					<Show when={props.viewMode === "details"}>
						<FileListHeader
							sortField={props.sortField}
							sortOrder={props.sortOrder}
							onSortChange={props.onSortChange}
						/>
					</Show>
					<div
						ref={containerRef}
						onPointerDown={handlePointerDown}
						onContextMenu={openBackgroundMenu}
						class={`relative flex-1 touch-pan-y custom-scrollbar content-start overflow-y-auto outline-none ${
							props.viewMode === "details" ? "[scrollbar-gutter:stable]" : ""
						}`}
					>
						<Show when={selectionBox()}>
							{(box) => (
								<div
									class="pointer-events-none absolute z-50 border border-accent bg-accent/20"
									style={{
										left: `${box().x}px`,
										top: `${box().y}px`,
										width: `${box().w}px`,
										height: `${box().h}px`,
									}}
								/>
							)}
						</Show>
						<Show when={dragState.isDragging}>
							<DragGhost
								count={dragState.sourceIds.length}
								position={dragState.cursorPos}
							/>
						</Show>
						<div
							role="listbox"
							aria-multiselectable="true"
							aria-busy={props.isBusy ? "true" : "false"}
							class={`${CONTAINER_CLASS[props.viewMode]} ${
								// The delay keeps short reloads from flickering.
								props.isBusy
									? "pointer-events-none opacity-60 transition-opacity delay-300"
									: ""
							}`}
						>
							<For each={props.items} keyed={(item) => item.id}>
								{(item) => (
									<FileItem
										item={item()}
										isSelected={selected().has(item().id)}
										isFocused={props.lastFocusedId === item().id}
										isSelectMode={props.isSelectMode}
										isCut={cutIds().has(item().id)}
										isDropTarget={dragState.dropTargetId === item().id}
										class={ITEM_CLASS[props.viewMode]}
										onSelect={props.onSelect}
										onOpen={props.onOpen}
										onContextMenu={props.onContextMenu}
										onDragStart={(id, start) => {
											if (props.canMove) handleDragStart(id, start);
										}}
									>
										<div
											class={
												isGrid()
													? "mb-1.5 flex h-12 w-14 items-center justify-center text-4xl"
													: "flex shrink-0 items-center"
											}
										>
											<FileIcon
												type={item().type}
												class={isGrid() ? "h-10 w-10" : "h-4 w-4"}
											/>
										</div>
										<div class="min-w-0 flex-1">
											<Show
												when={props.renamingId === item().id}
												fallback={
													<FileName
														name={item().name}
														title={item().id}
														query={props.searchQuery}
														wrap={isGrid()}
														class={`font-medium text-primary ${
															isGrid()
																? "px-1 text-center text-[11px] leading-tight"
																: ""
														}`}
													/>
												}
											>
												<RenameInput
													initialValue={item().name}
													selectStem={item().type !== FileType.FOLDER}
													onCommit={(value) => props.onRename(item().id, value)}
													onCancel={props.onRenameCancel}
													class="w-full"
												/>
											</Show>
										</div>
										<Show when={props.viewMode === "details"}>
											<div class="hidden truncate font-mono text-[11px] text-secondary tabular-nums md:block">
												{formatDateShort(item().updatedAt)}
											</div>
											<div class="hidden truncate text-[11px] text-secondary sm:block">
												{typeLabel(item().type)}
											</div>
											<div class="hidden text-right font-mono text-[11px] text-secondary tabular-nums sm:block">
												{formatSize(item().size)}
											</div>
										</Show>
									</FileItem>
								)}
							</For>
						</div>
					</div>
				</Show>
			</div>
		</Show>
	);
}
