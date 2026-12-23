import {
	createMemo,
	createSignal,
	createStore,
	onSettled,
	Show,
} from "solid-js";
import ConfirmModal from "~/components/modals/ConfirmModal";
import FilePreviewModal from "~/components/modals/FilePreviewModal";
import { createClipboard } from "~/primitives/create-clipboard";
import { createExplorerActions } from "~/primitives/create-explorer-actions";
import { createExplorerContextMenu } from "~/primitives/create-explorer-context-menu";
import { createFileFilter } from "~/primitives/create-file-filter";
import { createFileSystem } from "~/primitives/create-file-system";
import { createIsMobile } from "~/primitives/create-is-mobile";
import { createKeyboardShortcuts } from "~/primitives/create-keyboard-shortcuts";
import { createNavigation } from "~/primitives/create-navigation";
import { createSelection } from "~/primitives/create-selection";
import { config } from "~/services/config";
import { fileService } from "~/services/file-service";
import { __ } from "~/services/i18n";
import { notify, notifyError } from "~/services/notify";
import { initTheme } from "~/services/theme";
import {
	RECENT_ID,
	type FileSystemItem,
	type SortField,
	type ViewMode,
} from "~/types/explorer";
import { baseName } from "~/utils/path";
import AddressBar from "./AddressBar";
import ContextMenu from "./ContextMenu";
import Toaster from "./Toaster";
import { buildContextMenuItems } from "./context-menu-builder";
import FileList from "./file-list/FileList";
import MultiSelectOverlay from "./MultiSelectOverlay";
import PreviewPane from "./PreviewPane";
import Sidebar from "./Sidebar";
import Toolbar from "./Toolbar";

interface ConfirmConfig {
	isOpen: boolean;
	title: string;
	message: string;
	confirmLabel: string;
	action: () => void | Promise<void>;
}

export default function ExplorerScreen() {
	// `fs` is only used once navigation happens, after it has been created.
	const nav = createNavigation((id) => fs.openFolder(id));
	const fs = createFileSystem(nav.currentPathId, {
		onLoaded: (items) => selection.retain(items),
		onRenamed: (oldId, newId) => selection.replaceId(oldId, newId),
	});
	const filter = createFileFilter(fs.items);
	// Range selection follows the visible (filtered + sorted) order.
	const selection = createSelection(filter.filteredItems);
	const { selectedIds, select, setSelectedIds, lastFocusedId } = selection;
	const { clipboard, copy, cut, paste } = createClipboard(
		() => void fs.reloadCurrent(),
	);
	const { contextMenu, openContextMenu, openSidebarMenu, closeContextMenu } =
		createExplorerContextMenu(fs.items);

	const [viewMode, setViewMode] = createSignal<ViewMode>("grid");
	const [isMobileMenuOpen, setIsMobileMenuOpen] = createSignal(false);
	const [isSelectMode, setIsSelectMode] = createSignal(false);
	const [previewItem, setPreviewItem] = createSignal<FileSystemItem | null>(
		null,
	);
	const [isPreviewPanelOpen, setIsPreviewPanelOpen] = createSignal(false);
	const [confirmConfig, setConfirmConfig] = createStore<ConfirmConfig>({
		isOpen: false,
		title: "",
		message: "",
		confirmLabel: "",
		action: () => {},
	});

	const isMobile = createIsMobile();
	const currentPathId = nav.currentPathId;
	const { can } = config;

	/** Whether items can be created here: "Recent" isn't a directory. */
	const canCreate = () => can.write && currentPathId() !== RECENT_ID;
	const canPaste = () => canCreate() && !!clipboard();

	const itemsById = (ids: string[]) =>
		fs.items().filter((item) => ids.includes(item.id));
	const selectedItems = createMemo(() => itemsById(selectedIds()));

	onSettled(initTheme);

	const actions = createExplorerActions({
		selectedIds,
		setSelectedIds,
		navigate: nav.navigate,
		setPreviewItem,
		mutate: fs.mutate,
	});

	const closeConfirm = () =>
		setConfirmConfig((draft) => {
			draft.isOpen = false;
		});

	const activePreviewItem = createMemo(() => {
		const items = selectedItems();
		return items.length === 1 ? items[0] : null;
	});

	const handleNavigate = (id: string) => {
		nav.navigate(id);
		setSelectedIds([]);
	};

	const handleSortChange = (field: SortField) => {
		if (filter.sortField() === field) {
			filter.setSortOrder(filter.sortOrder() === "asc" ? "desc" : "asc");
		} else {
			filter.setSortField(field);
			filter.setSortOrder("asc");
		}
	};

	const copySelected = () => {
		if (can.write) copy(selectedItems());
	};
	const cutSelected = () => {
		if (can.write) cut(selectedItems());
	};

	/** Deleting is permanent (there is no trash), so it's always confirmed. */
	const deleteSelected = () => {
		const ids = selectedIds();
		if (ids.length === 0 || !can.delete) return;
		setConfirmConfig((draft) => {
			draft.title = __("Delete Permanently");
			draft.message =
				ids.length === 1
					? __(
							'Permanently delete "%s"? This cannot be undone.',
							baseName(ids[0]),
						)
					: __(
							"Permanently delete %d items? This cannot be undone.",
							ids.length,
						);
			draft.confirmLabel = __("Delete");
			draft.action = () => actions.handleDelete(ids);
			draft.isOpen = true;
		});
	};

	const startRenaming = (id: string) => {
		if (can.write) fs.setRenamingId(id);
	};
	const pasteHere = () => {
		if (canPaste()) void paste(currentPathId());
	};
	const newFolder = () => void fs.createFolder();
	const newFile = () => void fs.createFile();
	const uploadHere = (files: FileList) => {
		if (canCreate()) void fs.uploadFiles(files);
	};
	const togglePreview = () => setIsPreviewPanelOpen((open) => !open);

	const copyPaths = () =>
		void navigator.clipboard
			.writeText(selectedIds().join("\n"))
			.then(() => notify(__("Paths copied.")), notifyError);

	createKeyboardShortcuts({
		items: filter.filteredItems,
		viewMode,
		selectedIds,
		lastFocusedId,
		isSuspended: () =>
			!!previewItem() || confirmConfig.isOpen || contextMenu().isOpen,
		select,
		onCopy: copySelected,
		onCut: cutSelected,
		onPaste: pasteHere,
		onDelete: deleteSelected,
		onRename: startRenaming,
		onOpen: actions.handleOpen,
	});

	const contextMenuItems = createMemo(() =>
		buildContextMenuItems({
			item: contextMenu().item,
			isSidebar: contextMenu().isSidebar,
			canCreate: canCreate(),
			canPaste: canPaste(),
			selectedCount: selectedIds().length,
			onNavigate: handleNavigate,
			onOpen: actions.handleOpen,
			onCut: cutSelected,
			onCopy: copySelected,
			onCopyFolder: (item) => copy([item]),
			onPaste: pasteHere,
			onDelete: deleteSelected,
			onRename: startRenaming,
			onOpenProperties: () => setIsPreviewPanelOpen(true),
			onZip: actions.handleZip,
			onUnzip: actions.handleUnzip,
			onNewFolder: newFolder,
			onNewFile: newFile,
			onUpload: uploadHere,
			onDownload: actions.handleDownload,
		}),
	);

	const breadcrumbs = createMemo(() => fileService.getPath(currentPathId()));

	// Shared by the desktop (top) and mobile (bottom) toolbars; getters keep props reactive.
	const toolbarProps = {
		get canCreate() {
			return canCreate();
		},
		onNewFolder: newFolder,
		onNewFile: newFile,
		onUpload: uploadHere,
		get viewMode() {
			return viewMode();
		},
		onViewModeChange: setViewMode,
		get sortField() {
			return filter.sortField();
		},
		get sortOrder() {
			return filter.sortOrder();
		},
		onSortChange: handleSortChange,
		onOrderChange: filter.setSortOrder,
		get selectedCount() {
			return selectedIds().length;
		},
		onMobileMenuToggle: () => setIsMobileMenuOpen((open) => !open),
		onCopy: copySelected,
		onCut: cutSelected,
		onPaste: pasteHere,
		onDelete: deleteSelected,
		get canPaste() {
			return canPaste();
		},
		get isPreviewOpen() {
			return isPreviewPanelOpen();
		},
		onTogglePreview: togglePreview,
		get isSelectMode() {
			return isSelectMode();
		},
		onToggleSelectMode: () => setIsSelectMode((on) => !on),
	};

	return (
		<div
			data-component="ExplorerScreen"
			class="flex h-dvh w-screen flex-col overflow-hidden bg-app text-primary"
		>
			<AddressBar
				breadcrumbs={breadcrumbs()}
				canGoBack={nav.canGoBack()}
				canGoForward={nav.canGoForward()}
				onBack={nav.goBack}
				onForward={nav.goForward}
				onUp={() => void nav.goUp()}
				onNavigate={nav.navigate}
				onNavigateToPath={nav.navigateToPath}
				onRefresh={() => void fs.reloadCurrent()}
				searchQuery={filter.searchQuery()}
				onSearch={filter.setSearchQuery}
				isPreviewOpen={isPreviewPanelOpen()}
				onTogglePreview={togglePreview}
			/>

			<div class="hidden md:block">
				<Toolbar variant="desktop" {...toolbarProps} />
			</div>

			<div class="relative flex flex-1 overflow-hidden">
				<Sidebar
					currentPathId={currentPathId()}
					pathIds={breadcrumbs().map((b) => b.id)}
					selectedIds={selectedIds()}
					onNavigate={handleNavigate}
					onSelect={select}
					isOpenMobile={isMobileMenuOpen()}
					onCloseMobile={() => setIsMobileMenuOpen(false)}
					onContextMenu={openSidebarMenu}
				/>
				<main class="relative flex min-w-0 flex-1 flex-col overflow-hidden bg-main">
					<FileList
						items={filter.filteredItems()}
						viewMode={viewMode()}
						sortField={filter.sortField()}
						sortOrder={filter.sortOrder()}
						onSortChange={handleSortChange}
						selectedIds={selectedIds()}
						lastFocusedId={lastFocusedId()}
						onSelect={select}
						onOpen={actions.handleOpen}
						onContextMenu={openContextMenu}
						isLoading={fs.isLoading()}
						renamingId={fs.renamingId()}
						onRename={(id, name) => void fs.renameItem(id, name)}
						onRenameCancel={() => fs.setRenamingId(null)}
						cutItemIds={
							clipboard()?.operation === "move"
								? clipboard()!.items.map((item) => item.id)
								: []
						}
						canMove={can.write}
						onMove={(sourceIds, targetId) =>
							void fs.moveItems(itemsById(sourceIds), targetId)
						}
						canUpload={canCreate()}
						onUpload={uploadHere}
						searchQuery={filter.searchQuery()}
						isSelectMode={isSelectMode()}
					/>
				</main>

				{/* Mobile backdrop for the preview pane */}
				<Show when={isPreviewPanelOpen()}>
					<div
						class="fixed inset-0 z-30 bg-black/40 backdrop-blur-xs md:hidden"
						onClick={() => setIsPreviewPanelOpen(false)}
					/>
				</Show>
				<PreviewPane
					isOpen={isPreviewPanelOpen()}
					item={activePreviewItem()}
					selectedCount={selectedIds().length}
					onClose={() => setIsPreviewPanelOpen(false)}
					onItemChanged={() => void fs.reloadCurrent()}
				/>
			</div>

			<div class="border-t border-base-border md:hidden">
				<Toolbar variant="mobile" {...toolbarProps} />
			</div>

			<MultiSelectOverlay
				selectedCount={selectedIds().length}
				onClear={() => {
					setSelectedIds([]);
					setIsSelectMode(false);
				}}
				onSelectAll={() =>
					select(
						filter.filteredItems().map((i) => i.id),
						"set",
					)
				}
				onCopy={copySelected}
				onCut={cutSelected}
				onDelete={deleteSelected}
				onCopyPaths={copyPaths}
			/>

			<FilePreviewModal
				item={previewItem()}
				onClose={(refresh) => {
					setPreviewItem(null);
					if (refresh) void fs.reloadCurrent();
				}}
				onDownload={actions.handleDownload}
			/>

			<ContextMenu
				isOpen={contextMenu().isOpen && contextMenuItems().length > 0}
				position={{ x: contextMenu().x, y: contextMenu().y }}
				items={contextMenuItems()}
				onClose={closeContextMenu}
				title={contextMenu().item?.name}
				isMobile={isMobile()}
			/>

			<Toaster />

			<ConfirmModal
				isOpen={confirmConfig.isOpen}
				title={confirmConfig.title}
				message={confirmConfig.message}
				confirmLabel={confirmConfig.confirmLabel}
				danger
				onConfirm={() => {
					void confirmConfig.action();
					closeConfirm();
				}}
				onCancel={closeConfirm}
			/>
		</div>
	);
}
