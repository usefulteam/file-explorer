import { ChevronRight, RefreshCw } from "@lucide/solid";
import { createSignal, For, Show } from "solid-js";
import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import type { Breadcrumb, FileSystemItem } from "~/types/explorer";
import { focusOnMount } from "~/utils/dom";
import FileName from "../FileName";
import { __ } from "~/services/i18n";

interface PathBreadcrumbsProps {
	breadcrumbs: Breadcrumb[];
	onNavigate: (id: string) => void;
	onNavigateToPath: (path: string) => Promise<boolean>;
	onRefresh: () => void;
}

/** Keeps the subfolder menu inside the viewport (matches its `max-w` below). */
const MENU_MAX_WIDTH = 320;

function BreadcrumbItem(props: {
	crumb: Breadcrumb;
	isLast: boolean;
	onNavigate: (id: string) => void;
}) {
	// Where the open menu sits; null while closed. It is `fixed` because the address bar clips its overflow.
	const [menu, setMenu] = createSignal<{ left: number; top: number } | null>(
		null,
	);
	const isOpen = () => menu() !== null;
	const close = () => setMenu(null);
	/** Null while loading. */
	const [subFolders, setSubFolders] = createSignal<FileSystemItem[] | null>(
		null,
	);

	const handleToggle = async (
		e: MouseEvent & { currentTarget: HTMLButtonElement },
	) => {
		e.stopPropagation();
		if (isOpen()) return close();
		const { left, bottom } = e.currentTarget.getBoundingClientRect();
		setMenu({
			left: Math.max(8, Math.min(left, window.innerWidth - MENU_MAX_WIDTH - 8)),
			top: bottom + 6,
		});
		setSubFolders(null);
		try {
			setSubFolders(await fileService.getFolderChildren(props.crumb.id));
		} catch (error) {
			notifyError(error);
			close();
		}
	};

	return (
		<div
			data-component="BreadcrumbItem"
			class="relative flex shrink-0 items-center gap-0.5"
		>
			<button
				type="button"
				onClick={() => props.onNavigate(props.crumb.id)}
				class={`rounded px-1 py-0.5 transition-colors hover:bg-item-hover ${
					props.isLast
						? "max-w-35 font-medium text-primary sm:max-w-60"
						: "max-w-22.5 text-secondary sm:max-w-37.5"
				}`}
			>
				<FileName name={props.crumb.name} />
			</button>

			<button
				type="button"
				class={`rounded p-1 text-secondary transition-colors hover:bg-item-hover ${isOpen() ? "bg-item-hover" : ""}`}
				onClick={handleToggle}
				title={__("View Subfolders")}
			>
				<ChevronRight
					class={`h-3 w-3 transition-transform ${isOpen() ? "rotate-90" : ""}`}
				/>
			</button>

			<Show when={isOpen()}>
				<div class="fixed inset-0 z-60 cursor-default" onClick={close} />
				<div
					style={{
						left: `${menu()?.left ?? 0}px`,
						top: `${menu()?.top ?? 0}px`,
					}}
					class="fixed z-60 flex max-h-[60vh] max-w-[min(320px,80vw)] min-w-45 animate-in flex-col overflow-y-auto rounded-lg border border-base-border bg-main py-1.5 shadow-2xl duration-100 fade-in zoom-in-95"
				>
					<div class="px-3 py-1 text-[10px] font-bold tracking-tight text-secondary uppercase opacity-50 select-none">
						{__("Subfolders")}
					</div>
					<For
						each={subFolders() ?? []}
						fallback={
							<div class="px-3 py-2 text-[11px] text-secondary italic">
								{subFolders() ? __("No subfolders") : __("Loading...")}
							</div>
						}
					>
						{(folder) => (
							<button
								type="button"
								onClick={() => {
									props.onNavigate(folder.id);
									close();
								}}
								class="w-full shrink-0 px-3 py-1.5 text-left text-xs text-primary transition-colors hover:bg-item-hover hover:text-accent"
							>
								<FileName name={folder.name} />
							</button>
						)}
					</For>
				</div>
			</Show>
		</div>
	);
}

export default function PathBreadcrumbs(props: PathBreadcrumbsProps) {
	const [isEditing, setIsEditing] = createSignal(false);
	const [editValue, setEditValue] = createSignal("");
	const [hasError, setHasError] = createSignal(false);

	/** The current location's id: its WP-relative path, or "recent". */
	const fullPath = () => props.breadcrumbs.at(-1)?.id ?? "/";

	const startEdit = () => {
		setEditValue(fullPath());
		setHasError(false);
		setIsEditing(true);
	};

	const stopEdit = () => {
		setIsEditing(false);
		setHasError(false);
	};

	const handleKeyDown = async (e: KeyboardEvent) => {
		if (e.isComposing) return;
		if (e.key === "Enter") {
			if (await props.onNavigateToPath(editValue())) stopEdit();
			else setHasError(true);
		} else if (e.key === "Escape") {
			stopEdit();
		}
	};

	return (
		<div
			data-component="PathBreadcrumbs"
			onClick={(e) => {
				if (e.target === e.currentTarget) startEdit();
			}}
			class={`group mx-1 flex h-8 min-w-0 flex-1 cursor-text items-center overflow-hidden rounded-md border bg-address px-2 py-1 transition-colors focus-within:bg-main hover:bg-item-hover sm:mx-2 sm:px-3 ${
				hasError()
					? "border-red-500 bg-red-500/10"
					: "border-transparent focus-within:border-accent hover:border-base-border"
			}`}
		>
			<Show
				when={isEditing()}
				fallback={
					<>
						<div
							class="scrollbar-hide flex h-full w-full items-center gap-1 overflow-x-auto text-xs whitespace-nowrap text-secondary sm:text-sm"
							onClick={(e) => e.stopPropagation()}
						>
							<For each={props.breadcrumbs} keyed={(crumb) => crumb.id}>
								{(crumb, index) => (
									<BreadcrumbItem
										crumb={crumb()}
										isLast={index() === props.breadcrumbs.length - 1}
										onNavigate={props.onNavigate}
									/>
								)}
							</For>
							<div class="h-full min-w-5 flex-1" onClick={startEdit} />
						</div>
						<button
							type="button"
							onClick={(e) => {
								e.stopPropagation();
								props.onRefresh();
							}}
							class="ml-auto shrink-0 rounded-full p-1 hover:bg-item-hover"
							title={__("Refresh")}
						>
							<RefreshCw class="h-3.5 w-3.5 text-secondary" />
						</button>
					</>
				}
			>
				<div class="flex min-w-0 flex-1 items-center">
					<input
						ref={focusOnMount()}
						type="text"
						value={editValue()}
						onInput={(e) => {
							setEditValue(e.currentTarget.value);
							if (hasError()) setHasError(false);
						}}
						onKeyDown={handleKeyDown}
						onBlur={stopEdit}
						class="flex-1 border-none bg-transparent text-xs text-primary outline-none sm:text-sm"
						placeholder={__("Type path and press Enter...")}
						aria-label={__("Location")}
					/>
					<Show when={hasError()}>
						<span class="ml-1.5 shrink-0 animate-in text-[10px] font-semibold text-red-500 fade-in">
							{__("Path not found")}
						</span>
					</Show>
				</div>
			</Show>
		</div>
	);
}
