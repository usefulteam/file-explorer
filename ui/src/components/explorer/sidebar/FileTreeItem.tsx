import { ChevronRight, Folder } from "@lucide/solid";
import { For, Match, Show, Switch } from "solid-js";
import type { FolderTree } from "~/primitives/create-folder-tree";
import type { FileSystemItem } from "~/types/explorer";
import FileName from "../FileName";
import { __ } from "~/services/i18n";

interface FileTreeItemProps {
	tree: FolderTree;
	item: FileSystemItem;
	level: number;
	currentPathId: string;
	pathIds: string[];
	onNavigate: (id: string) => void;
	onContextMenu: (item: FileSystemItem, x: number, y: number) => void;
	filterQuery: string;
}

export default function FileTreeItem(props: FileTreeItemProps) {
	const children = () => props.tree.childrenOf(props.item.id) ?? [];
	const isLoading = () => props.tree.isLoading(props.item.id);

	const isActive = () => props.currentPathId === props.item.id;
	const isParentOfActive = () =>
		props.pathIds.includes(props.item.id) && !isActive();

	const matches = (item: FileSystemItem) =>
		item.name.toLowerCase().includes(props.filterQuery.trim().toLowerCase());

	/** Whether a folder below this one matches, as far as they are loaded. */
	const matchesInside = (id: string): boolean =>
		(props.tree.childrenOf(id) ?? []).some(
			(child) => matches(child) || matchesInside(child.id),
		);

	const isFiltering = () => props.filterQuery.trim() !== "";
	const isExpanded = () =>
		props.tree.isExpanded(props.item.id) ||
		(isFiltering() && matchesInside(props.item.id));
	const isShown = () =>
		!isFiltering() ||
		props.level === 0 ||
		props.pathIds.includes(props.item.id) ||
		matches(props.item) ||
		matchesInside(props.item.id);

	const setIsExpanded = (value: boolean) =>
		props.tree.setIsExpanded(props.item.id, value);

	const navigateHere = () => {
		props.onNavigate(props.item.id);
		props.tree.open(props.item.id);
	};

	const handleToggle = (e: MouseEvent) => {
		e.stopPropagation();
		setIsExpanded(!isExpanded());
	};

	const handleKeyDown = (e: KeyboardEvent) => {
		if (e.key === "Enter" || e.key === " ") {
			e.preventDefault();
			navigateHere();
		} else if (e.key === "ArrowRight" && !isExpanded()) {
			e.preventDefault();
			setIsExpanded(true);
		} else if (e.key === "ArrowLeft" && isExpanded()) {
			e.preventDefault();
			setIsExpanded(false);
		}
	};

	const rowClass = () =>
		isActive()
			? "bg-item-selected text-accent font-semibold"
			: "hover:bg-item-hover text-primary";

	return (
		<Show when={isShown()}>
			<div data-component="FileTreeItem" class="flex flex-col">
				<div
					onClick={navigateHere}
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
									<For each={children()} keyed={(child) => child.id}>
										{(child) => (
											<FileTreeItem
												tree={props.tree}
												item={child()}
												level={props.level + 1}
												currentPathId={props.currentPathId}
												pathIds={props.pathIds}
												onNavigate={props.onNavigate}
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
