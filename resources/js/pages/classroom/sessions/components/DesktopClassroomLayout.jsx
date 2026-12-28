import ChatPanel from './ChatPanel';
import ParticipantsPanel from './ParticipantsPanel';
import ResourcesPanel from './ResourcesPanel';

export default function DesktopClassroomLayout({
    videoStage,
    resources,
    messages,
    currentUser,
    permissions,
    participants,
    selectedParticipant,
    onSelectParticipant,
    isUploadingResource,
    isDeletingResource,
    onUploadResource,
    onDeleteResource,
    isSendingMessage,
    onSendMessage,
    isModeratingParticipant,
    onModerateParticipant,
}) {
    const showChat = Boolean(permissions?.can_send_message);
    const showResources = Boolean(permissions?.can_upload_resource);

    return (
        <>
            <div className="flex min-w-0 flex-1 flex-col gap-4 h-full min-h-0">
                {videoStage}

                {/* Desktop: chat & resources sit side by side under the video */}
                {(showResources || showChat) && (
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
                )}
            </div>

            {/* Desktop: participants sidebar always visible on the right */}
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
        </>
    );
}
