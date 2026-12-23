import type { LucideIcon } from "@lucide/solid";
import { ArrowLeft, Clock, House, Search, Star, X } from "@lucide/solid";
import { createSignal, dynamicComponent, For, Show } from "solid-js";
import type { SelectFn } from "~/primitives/create-selection";
import { config } from "~/services/config";
import { fileService, folderItem } from "~/services/file-service";
import { RECENT_ID, ROOT_ID, type FileSystemItem } from "~/types/explorer";
import FileTreeItem from "./sidebar/FileTreeItem";
import { __ } from "~/services/i18n";

interface SidebarProps {
	currentPathId: string;
	pathIds: string[];
	selectedIds: string[];
	onNavigate: (id: string) => void;
	onSelect: SelectFn;
	isOpenMobile: boolean;
	onCloseMobile: () => void;
	onContextMenu: (item: FileSystemItem, x: number, y: number) => void;
}

function SidebarItem(props: {
	icon: LucideIcon;
	iconClass?: string;
	label: string;
	active?: boolean;
	onClick: () => void;
	onContextMenu?: (e: MouseEvent) => void;
}) {
	const Icon = dynamicComponent(() => props.icon);
	return (
		<button
			type="button"
			data-component="SidebarItem"
			onClick={() => props.onClick()}
			onContextMenu={(e) => props.onContextMenu?.(e)}
			class={`group mb-0.5 flex w-full items-center gap-3 rounded-md px-3 py-2 text-sm select-none focus-visible:ring-2 focus-visible:ring-accent/50 focus-visible:outline-none focus-visible:ring-inset ${
				props.active
					? "bg-item-selected font-medium text-accent"
					: "text-primary hover:bg-item-hover"
			}`}
		>
			<span
				class={
					props.active
						? "text-accent"
						: "text-secondary group-hover:text-primary"
				}
			>
				<Icon class={`h-4 w-4 ${props.iconClass ?? ""}`} />
			</span>
			<span class="flex-1 truncate text-left" title={props.label}>
				{props.label}
			</span>
		</button>
	);
}

function SectionLabel(props: { label: string }) {
	return (
		<div
			data-component="SectionLabel"
			class="px-3 pt-4 pb-2 text-[11px] font-bold tracking-wider text-secondary uppercase opacity-70 select-none"
		>
			{props.label}
		</div>
	);
}

export default function Sidebar(props: SidebarProps) {
	const [filterQuery, setFilterQuery] = createSignal("");
	const handleNav = (id: string) => {
		props.onNavigate(id);
		props.onCloseMobile();
	};

	return (
		<>
			{/* Mobile backdrop */}
			<Show when={props.isOpenMobile}>
				<div
					class="fixed inset-0 z-40 animate-in bg-black/50 backdrop-blur-xs duration-200 fade-in md:hidden"
					onClick={() => props.onCloseMobile()}
				/>
			</Show>

			<aside
				data-component="Sidebar"
				class={`fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r border-base-border bg-sidebar shadow-xl transition-transform duration-200 ease-in-out md:static md:shadow-none ${
					props.isOpenMobile
						? "translate-x-0"
						: "-translate-x-full md:translate-x-0"
				}`}
			>
				{/* Mobile header */}
				<div class="flex items-center justify-between border-b border-base-border p-3 md:hidden">
					<span class="text-sm font-semibold text-primary">
						{__("Folders")}
					</span>
					<button
						type="button"
						onClick={() => props.onCloseMobile()}
						class="rounded-md p-1 text-secondary hover:bg-item-hover"
						title={__("Close sidebar")}
					>
						<X class="h-5 w-5" />
					</button>
				</div>

				{/* Folder filter */}
				<div class="border-b border-base-border/50 p-3">
					<div class="group relative">
						<Search class="absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-secondary transition-colors group-focus-within:text-accent" />
						<input
							type="text"
							placeholder={__("Filter folders...")}
							value={filterQuery()}
							onInput={(e) => setFilterQuery(e.currentTarget.value)}
							class="w-full rounded-md border border-base-border/50 bg-address py-1.5 pr-8 pl-8 text-xs text-primary transition-all outline-none focus:border-accent/50 focus:ring-1 focus:ring-accent/20"
						/>
						<Show when={filterQuery()}>
							<button
								type="button"
								onClick={() => setFilterQuery("")}
								class="absolute top-1/2 right-2 -translate-y-1/2 rounded-full p-0.5 text-secondary hover:bg-item-hover"
								title={__("Clear filter")}
							>
								<X class="h-3 w-3" />
							</button>
						</Show>
					</div>
				</div>

				<div class="flex-1 custom-scrollbar overflow-y-auto p-2">
					<SectionLabel label={__("Quick Access")} />
					<SidebarItem
						icon={House}
						label={__("Home")}
						active={props.currentPathId === ROOT_ID}
						onClick={() => handleNav(ROOT_ID)}
					/>
					<For each={fileService.pinnedItems()}>
						{(item) => (
							<SidebarItem
								icon={Star}
								iconClass="text-accent/80"
								label={item.name}
								active={props.currentPathId === item.id}
								onClick={() => handleNav(item.id)}
								onContextMenu={(e) => {
									e.preventDefault();
									props.onContextMenu(item, e.clientX, e.clientY);
								}}
							/>
						)}
					</For>
					<SidebarItem
						icon={Clock}
						label={__("Recent")}
						active={props.currentPathId === RECENT_ID}
						onClick={() => handleNav(RECENT_ID)}
					/>
					<SectionLabel label={__("Folders")} />
					<FileTreeItem
						item={folderItem(ROOT_ID, __("Site root"))}
						level={0}
						currentPathId={props.currentPathId}
						selectedIds={props.selectedIds}
						pathIds={props.pathIds}
						onNavigate={handleNav}
						onSelect={props.onSelect}
						onContextMenu={props.onContextMenu}
						filterQuery={filterQuery()}
					/>
				</div>

				<a
					href={config.adminUrl}
					class="flex items-center gap-3 border-t border-base-border px-4 py-2.5 text-xs text-secondary transition-colors hover:bg-item-hover hover:text-primary"
				>
					<ArrowLeft class="h-4 w-4" /> {__("Back to WordPress")}
				</a>
			</aside>
		</>
	);
}
