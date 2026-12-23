import { ChevronRight, Folder } from "@lucide/solid";
import { createSignal, For, Match, Show, Switch } from "solid-js";
import type { SelectFn } from "~/primitives/create-selection";
import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import type { FileSystemItem, SelectMode } from "~/types/explorer";
import FileName from "../FileName";
import { __ } from "~/services/i18n";

interface FileTreeItemProps {
	item: FileSystemItem;
	level: number;
	currentPathId: string;
	selectedIds: string[];
	pathIds: string[];
	onNavigate: (id: string) => void;
	onSelect: SelectFn;
	onContextMenu: (item: FileSystemItem, x: number, y: number) => void;
	filterQuery: string;
}

export default function FileTreeItem(props: FileTreeItemProps) {
	const [isExpanded, setIsExpanded] = createSignal(false);
	const [children, setChildren] = createSignal<FileSystemItem[]>([]);
	const [isLoading, setIsLoading] = createSignal(false);
	const [hasLoaded, setHasLoaded] = createSignal(false);

	const isActive = () => props.currentPathId === props.item.id;
	const isSelected = () => props.selectedIds.includes(props.item.id);
	const isParentOfActive = () =>
		props.pathIds.includes(props.item.id) && !isActive();

	const matchesFilter = () =>
		!props.filterQuery ||
		props.item.name.toLowerCase().includes(props.filterQuery.toLowerCase());

	const loadSubfolders = async () => {
		if (hasLoaded() || isLoading()) return;
		setIsLoading(true);
		try {
			setChildren(await fileService.getFolderChildren(props.item.id));
			setHasLoaded(true);
		} catch (error) {
			notifyError(error);
		} finally {
			setIsLoading(false);
		}
	};

	const navigateHere = () => {
		props.onNavigate(props.item.id);
		void loadSubfolders();
	};

	const handleToggle = (e: MouseEvent) => {
		e.stopPropagation();
		const next = !isExpanded();
		setIsExpanded(next);
		if (next) void loadSubfolders();
	};

	const handleClick = (e: MouseEvent) => {
		const mode: SelectMode = e.shiftKey
			? "range"
			: e.ctrlKey || e.metaKey
				? "toggle"
				: "set";
		if (mode === "set") navigateHere();
		else props.onSelect(props.item.id, mode);
	};

	const handleKeyDown = (e: KeyboardEvent) => {
		if (e.key === "Enter" || e.key === " ") {
			e.preventDefault();
			navigateHere();
		} else if (e.key === "ArrowRight" && !isExpanded()) {
			e.preventDefault();
			setIsExpanded(true);
			void loadSubfolders();
		} else if (e.key === "ArrowLeft" && isExpanded()) {
			e.preventDefault();
			setIsExpanded(false);
		}
	};

	const rowClass = () =>
		isActive()
			? "bg-item-selected text-accent font-semibold"
			: isSelected()
				? "bg-accent/10 border-accent/20 border-l-2"
				: "hover:bg-item-hover text-primary";

	return (
		<Show when={!props.filterQuery || matchesFilter() || isParentOfActive()}>
			<div data-component="FileTreeItem" class="flex flex-col">
				<div
					onClick={handleClick}
					onContextMenu={(e) => {
						e.preventDefault();
						e.stopPropagation();
						props.onContextMenu(props.item, e.clientX, e.clientY);
					}}
					onKeyDown={handleKeyDown}
					tabindex={0}
					role="treeitem"
					aria-expanded={isExpanded() ? "true" : "false"}
					aria-selected={isActive() ? "true" : "false"}
					class={`group relative flex cursor-pointer items-center gap-1 rounded-md py-1 pr-2 text-sm select-none focus-visible:z-10 focus-visible:ring-1 focus-visible:ring-accent/70 focus-visible:outline-none focus-visible:ring-inset ${rowClass()} ${
						isParentOfActive() ? "text-primary" : ""
					}`}
					style={{ "padding-left": `${props.level * 12 + 4}px` }}
				>
					<button
						type="button"
						onClick={handleToggle}
						tabindex={-1}
						class={`shrink-0 rounded p-1 transition-transform duration-200 hover:bg-item-hover ${
							isExpanded() ? "rotate-90" : ""
						} ${isLoading() ? "animate-pulse" : ""}`}
						aria-label={isExpanded() ? __("Collapse") : __("Expand")}
					>
						<ChevronRight
							class={`h-3.5 w-3.5 ${isActive() ? "text-accent" : "text-secondary"}`}
						/>
					</button>

					<Folder
						class={`h-4 w-4 shrink-0 ${
							isActive()
								? "fill-accent/20 text-accent"
								: "fill-yellow-500/10 text-yellow-500"
						}`}
					/>

					<FileName
						name={props.item.name}
						query={props.filterQuery}
						class="ml-0.5 flex-1"
					/>
				</div>

				<Show when={isExpanded()}>
					<div class="relative" role="group">
						<div
							class="absolute top-0 bottom-0 left-0 w-px bg-base-border opacity-25"
							style={{ "margin-left": `${props.level * 12 + 10}px` }}
						/>

						<div class="flex flex-col">
							<Switch>
								<Match when={children().length > 0}>
									<For each={children()}>
										{(child) => (
											<FileTreeItem
												item={child}
												level={props.level + 1}
												currentPathId={props.currentPathId}
												selectedIds={props.selectedIds}
												pathIds={props.pathIds}
												onNavigate={props.onNavigate}
												onSelect={props.onSelect}
												onContextMenu={props.onContextMenu}
												filterQuery={props.filterQuery}
											/>
										)}
									</For>
								</Match>
								<Match when={isLoading()}>
									<div
										class="animate-pulse py-1 text-[10px] text-secondary"
										style={{
											"padding-left": `${(props.level + 1) * 12 + 20}px`,
										}}
									>
										{__("Loading...")}
									</div>
								</Match>
								<Match when={true}>
									<div
										class="py-1 text-[10px] text-secondary italic opacity-40 select-none"
										style={{
											"padding-left": `${(props.level + 1) * 12 + 20}px`,
										}}
									>
										{__("Empty")}
									</div>
								</Match>
							</Switch>
						</div>
					</div>
				</Show>
			</div>
		</Show>
	);
}
