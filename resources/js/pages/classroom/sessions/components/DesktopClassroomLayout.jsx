import ChatPanel from './ChatPanel';
import ParticipantsPanel from './ParticipantsPanel';
import ResourcesPanel from './ResourcesPanel';

/** Chat & resources, side by side under the video. */
export function DesktopVideoPanels({
    resources,
    messages,
    currentUser,
    permissions,
    isUploadingResource,
    isDeletingResource,
    onUploadResource,
    onDeleteResource,
    isSendingMessage,
    onSendMessage,
}) {
    const showChat = Boolean(permissions?.can_send_message);
    const showResources = Boolean(permissions?.can_upload_resource);

    if (!showResources && !showChat) {
        return null;
    }

    return (
        <div className="grid min-h-0 flex-1 auto-cols-fr grid-flow-col gap-4 rounded-2xl">
            {showResources && (
                <ResourcesPanel
                    resources={resources}
                    permissions={permissions}
                    isUploading={isUploadingResource}
                    isDeleting={isDeletingResource}
                    onUploadResource={onUploadResource}
                    onDeleteResource={onDeleteResource}
                    className="flex h-full min-h-0"
                />
            )}
            {showChat && (
                <ChatPanel
                    messages={messages}
                    currentUser={currentUser}
                    permissions={permissions}
                    isSending={isSendingMessage}
                    onSendMessage={onSendMessage}
                    className="flex h-full min-w-0 flex-1"
                />
            )}
        </div>
    );
}

/** Participants, always visible on the right. */
export function DesktopParticipantsSidebar({
    currentUser,
    permissions,
    participants,
    selectedParticipant,
    onSelectParticipant,
    isModeratingParticipant,
    onModerateParticipant,
}) {
    return (
        <aside
            className="flex h-[619px] w-full  shrink-0 flex-col gap-4 rounded-2xl"
            role="region"
            aria-label="Participants"
        >
            <ParticipantsPanel
                participants={participants}
                currentUser={currentUser}
                permissions={permissions}
                selectedParticipant={selectedParticipant}
                onSelectParticipant={onSelectParticipant}
                isModerating={isModeratingParticipant}
                onModerateParticipant={onModerateParticipant}
                className="flex  h-[100px] flex-1"
            />
        </aside>
    );
}
