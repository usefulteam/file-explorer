import {
	createMemo,
	createSignal,
	createStore,
	onSettled,
	Show,
} from "solid-js";
import ConfirmModal, {
	type ConfirmRequest,
} from "~/components/modals/ConfirmModal";
import FilePreviewModal from "~/components/modals/FilePreviewModal";
import { createClipboard } from "~/primitives/create-clipboard";
import { createDropGuard } from "~/primitives/create-drop-guard";
import { createExplorerActions } from "~/primitives/create-explorer-actions";
import { createExplorerContextMenu } from "~/primitives/create-explorer-context-menu";
import { createFileFilter } from "~/primitives/create-file-filter";
import { createFileSystem } from "~/primitives/create-file-system";
import { createFolderTree } from "~/primitives/create-folder-tree";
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
	ROOT_ID,
	type FileSystemItem,
	type ViewMode,
} from "~/types/explorer";
import AddressBar from "./AddressBar";
import ContextMenu from "./ContextMenu";
import Toaster from "./Toaster";
import { buildContextMenuItems } from "./context-menu-builder";
import FileList from "./file-list/FileList";
import MultiSelectOverlay from "./MultiSelectOverlay";
import PreviewPane from "./PreviewPane";
import Sidebar from "./Sidebar";
import Toolbar from "./Toolbar";

interface ConfirmConfig extends ConfirmRequest {
	isOpen: boolean;
}

export default function ExplorerScreen() {
	// `fs` is only used once navigation happens, after it has been created.
	const nav = createNavigation((id) => {
		filter.setSearchQuery("");
		fs.openFolder(id);
	});
	const tree = createFolderTree();
	const fs = createFileSystem(nav.currentPathId, {
		onLoaded: (items) => selection.retain(items),
		onRenamed: (oldId, newId) => selection.replaceId(oldId, newId),
		onFoldersChanged: tree.refresh,
	});
	const filter = createFileFilter(
		fs.items,
		() => nav.currentPathId() === RECENT_ID,
	);
	// Range selection follows the visible (filtered + sorted) order.
	const selection = createSelection(filter.filteredItems);
	const { selectedIds, select, setSelectedIds, lastFocusedId } = selection;
	const { clipboard, copy, cut, paste } = createClipboard(fs.mutate);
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

	const itemsById = (ids: string[]) => {
		const wanted = new Set(ids);
		return fs.items().filter((item) => wanted.has(item.id));
	};
	const selectedItems = createMemo(() => itemsById(selectedIds()));

	onSettled(initTheme);
	onSettled(() => tree.setIsExpanded(ROOT_ID, true));
	createDropGuard();

	const actions = createExplorerActions({
		selectedIds,
		setSelectedIds,
		navigate: nav.navigate,
		setPreviewItem,
		mutate: fs.mutate,
	});

	const confirm = (request: ConfirmRequest) =>
		setConfirmConfig((draft) => {
			Object.assign(draft, request, { isOpen: true });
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
		confirm({
			title: __("Delete Permanently"),
			// The whole path: in "Recent", the name alone could be any file.
			message:
				ids.length === 1
					? __('Permanently delete "%s"? This cannot be undone.', ids[0])
					: __(
							"Permanently delete %d items? This cannot be undone.",
							ids.length,
						),
			confirmLabel: __("Delete"),
			action: () => void actions.handleDelete(ids),
		});
	};

	const startRenaming = (id: string) => {
		if (can.write) fs.setRenamingId(id);
	};
	const pasteHere = () => {
		// Not twice when the shortcut or button is pressed again meanwhile.
		if (canPaste() && !fs.isLoading()) void paste(currentPathId());
	};
	// A search could hide the new item.
	const newFolder = () => {
		filter.setSearchQuery("");
		void fs.createFolder();
	};
	const newFile = () => {
		filter.setSearchQuery("");
		void fs.createFile();
	};
	const uploadHere = (files: FileList) => {
		if (canCreate()) void fs.uploadFiles(files);
	};
	const refresh = () => {
		void fs.reloadCurrent();
		tree.refresh();
	};
	const togglePreview = () => setIsPreviewPanelOpen((open) => !open);

	const copyPaths = () =>
		void navigator.clipboard
			.writeText(selectedIds().join("\n"))
			.then(() => notify(__("Paths copied.")), notifyError);

	const hasDialog = () => !!previewItem() || confirmConfig.isOpen;

	createKeyboardShortcuts({
		items: filter.filteredItems,
		viewMode,
		selectedIds,
		lastFocusedId,
		isSuspended: () => hasDialog() || isMenuOpen() || fs.isLoading(),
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

	/** There may be nothing to offer, e.g. on the background of "Recent". */
	const isMenuOpen = () =>
		contextMenu().isOpen && contextMenuItems().length > 0;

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
		onSortChange: filter.changeSort,
		onOrderChange: filter.changeOrder,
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
			{/* Out of reach while a dialog is open */}
			<div class="flex min-h-0 flex-1 flex-col" inert={hasDialog()}>
				<AddressBar
					breadcrumbs={breadcrumbs()}
					canGoBack={nav.canGoBack()}
					canGoForward={nav.canGoForward()}
					onBack={nav.goBack}
					onForward={nav.goForward}
					onUp={() => void nav.goUp()}
					onNavigate={nav.navigate}
					onNavigateToPath={nav.navigateToPath}
					onRefresh={refresh}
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
						tree={tree}
						currentPathId={currentPathId()}
						pathIds={breadcrumbs().map((b) => b.id)}
						onNavigate={handleNavigate}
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
							onSortChange={filter.changeSort}
							selectedIds={selectedIds()}
							lastFocusedId={lastFocusedId()}
							onSelect={select}
							onOpen={actions.handleOpen}
							onContextMenu={openContextMenu}
							isOpening={fs.isLoading() && fs.items().length === 0}
							isBusy={fs.isLoading()}
							progress={fs.progress()}
							error={fs.loadError()}
							onRetry={() => void fs.reloadCurrent()}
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
			</div>

			<FilePreviewModal
				item={previewItem()}
				isCovered={confirmConfig.isOpen}
				confirm={confirm}
				onClose={() => setPreviewItem(null)}
				onSaved={() => void fs.reloadCurrent()}
				onDownload={actions.handleDownload}
			/>

			<ContextMenu
				isOpen={isMenuOpen()}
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
					confirmConfig.action();
					closeConfirm();
				}}
				onCancel={closeConfirm}
			/>
		</div>
	);
}
