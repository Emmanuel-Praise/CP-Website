<div class="dashboard-content active">
    <div class="messaging-wrapper">
        <!-- Left Panel - Conversation List -->
        <div class="msg-conv-panel" id="msgConvPanel">
            <div class="msg-conv-header">
                <div class="msg-conv-header-left">
                    <div class="msg-conv-avatar" id="msgUserAvatar">?</div>
                    <div>
                        <div class="msg-conv-title">Chats</div>
                        <div class="msg-conv-subtitle" id="msgConvSubtitle">All conversations</div>
                    </div>
                </div>
                <div class="msg-conv-header-actions">
                    <button class="msg-icon-btn" onclick="toggleMsgSearch()" title="Search">
                        <i class="fas fa-search"></i>
                    </button>
                    <button class="msg-icon-btn" onclick="showNewChatModal()" title="New Chat">
                        <i class="fas fa-plus"></i>
                    </button>
                </div>
            </div>

            <!-- Search Bar -->
            <div class="msg-search-bar" id="msgSearchBar" style="display:none;">
                <i class="fas fa-search"></i>
                <input type="text" id="msgSearchInput" placeholder="Search conversations..." oninput="filterConversations(this.value)">
                <button class="msg-icon-btn" onclick="toggleMsgSearch()"><i class="fas fa-times"></i></button>
            </div>

            <!-- Tabs -->
            <div class="msg-tabs">
                <button class="msg-tab active" data-filter="all" onclick="setMsgFilter('all')">All</button>
                <button class="msg-tab" data-filter="private" onclick="setMsgFilter('private')">Private</button>
                <button class="msg-tab" data-filter="group" onclick="setMsgFilter('group')">Groups</button>
                <button class="msg-tab" data-filter="course" onclick="setMsgFilter('course')">Courses</button>
            </div>

            <!-- Conversation List (scrollable) -->
            <div class="msg-conv-list" id="msgConvList"></div>
            <div class="msg-conv-loading" id="msgConvLoading">
                <div class="msg-spinner"></div>
                <span>Loading conversations...</span>
            </div>
        </div>

        <!-- Right Panel - Chat Area -->
        <div class="msg-chat-panel" id="msgChatPanel">
            <!-- Empty State -->
            <div class="msg-empty-state" id="msgEmptyState">
                <div class="msg-empty-icon"><i class="fas fa-comment-dots"></i></div>
                <h3>Your Messages</h3>
                <p>Select a conversation to start chatting</p>
            </div>

            <!-- Chat Header -->
            <div class="msg-chat-header" id="msgChatHeader" style="display:none;">
                <button class="msg-back-btn" onclick="backToConversations()"><i class="fas fa-arrow-left"></i></button>
                <div class="msg-chat-avatar" id="msgChatAvatar">?</div>
                <div class="msg-chat-info">
                    <div class="msg-chat-name" id="msgChatName">Chat</div>
                    <div class="msg-chat-status" id="msgChatStatus">
                        <span class="msg-status-dot offline"></span>
                        <span id="msgChatStatusText">Offline</span>
                    </div>
                </div>
                <div class="msg-chat-actions">
                    <button class="msg-icon-btn" onclick="showGroupInfo()" title="Info">
                        <i class="fas fa-info-circle"></i>
                    </button>
                    <button class="msg-icon-btn" onclick="showChatMenu()" title="More">
                        <i class="fas fa-ellipsis-v"></i>
                    </button>
                </div>
            </div>

            <!-- Messages Area (scrollable) -->
            <div class="msg-messages-area" id="msgMessagesArea" style="display:none;">
                <div class="msg-load-more" id="msgLoadMore" style="display:none;">
                    <button class="msg-load-more-btn" onclick="loadMoreMessages()">Load older messages</button>
                </div>
                <div class="msg-messages-container" id="msgMessagesContainer"></div>
                <div class="msg-messages-typing" id="msgTypingIndicator" style="display:none;">
                    <div class="msg-typing-dots"><span></span><span></span><span></span></div>
                    <span id="msgTypingText">typing...</span>
                </div>
            </div>

            <!-- Reply Preview -->
            <div class="msg-reply-preview" id="msgReplyPreview" style="display:none;">
                <div class="msg-reply-content">
                    <div class="msg-reply-sender" id="msgReplySender">Replying to</div>
                    <div class="msg-reply-text" id="msgReplyText"></div>
                </div>
                <button class="msg-icon-btn" onclick="cancelReply()"><i class="fas fa-times"></i></button>
            </div>

            <!-- Input Area -->
            <div class="msg-input-area" id="msgInputArea" style="display:none;">
                <div class="msg-input-wrapper">
                    <button class="msg-input-btn" onclick="showEmojiPicker()" title="Emoji"><i class="far fa-smile"></i></button>
                    <input type="text" class="msg-input" id="msgInput" placeholder="Type a message..." disabled>
                    <button class="msg-input-btn" onclick="showAttachmentMenu()" title="Attach"><i class="fas fa-paperclip"></i></button>
                    <button class="msg-input-btn" onclick="openCamera()" title="Camera"><i class="fas fa-camera"></i></button>
                    <button class="msg-input-btn" onclick="showVoiceRecorder()" id="msgVoiceBtn" title="Voice"><i class="fas fa-microphone"></i></button>
                </div>
                <button class="msg-send-btn" id="msgSendBtn" onclick="sendMessage()" disabled>
                    <i class="fas fa-paper-plane"></i>
                </button>
                <!-- Voice Recording UI -->
                <div class="msg-voice-recorder" id="msgVoiceRecorder" style="display:none;">
                    <div class="msg-voice-pulse"></div>
                    <span class="msg-voice-timer" id="msgVoiceTimer">00:00</span>
                    <span class="msg-voice-hint">Slide to cancel</span>
                    <button class="msg-voice-cancel" onclick="cancelVoiceRecording()"><i class="fas fa-trash"></i></button>
                    <button class="msg-voice-send" onclick="sendVoiceRecording()"><i class="fas fa-check"></i></button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Emoji Picker -->
<div class="msg-emoji-picker" id="msgEmojiPicker" style="display:none;">
    <div class="msg-emoji-grid">
        <span onclick="insertEmoji('😀')">😀</span>
        <span onclick="insertEmoji('😂')">😂</span>
        <span onclick="insertEmoji('❤️')">❤️</span>
        <span onclick="insertEmoji('😍')">😍</span>
        <span onclick="insertEmoji('👍')">👍</span>
        <span onclick="insertEmoji('🔥')">🔥</span>
        <span onclick="insertEmoji('🎉')">🎉</span>
        <span onclick="insertEmoji('🙏')">🙏</span>
        <span onclick="insertEmoji('😢')">😢</span>
        <span onclick="insertEmoji('😡')">😡</span>
        <span onclick="insertEmoji('🥳')">🥳</span>
        <span onclick="insertEmoji('💯')">💯</span>
        <span onclick="insertEmoji('❓')">❓</span>
        <span onclick="insertEmoji('✅')">✅</span>
        <span onclick="insertEmoji('⭐')">⭐</span>
        <span onclick="insertEmoji('👋')">👋</span>
    </div>
</div>

<!-- New Chat Modal -->
<div class="msg-modal-overlay" id="newChatModal" onclick="if(event.target===this)closeNewChatModal()" style="display:none;">
    <div class="msg-modal">
        <div class="msg-modal-header">
            <h3>New Chat</h3>
            <button onclick="closeNewChatModal()" class="msg-modal-close">&times;</button>
        </div>
        <div class="msg-modal-tabs">
            <button class="msg-modal-tab active" onclick="switchMsgModalTab('contacts')" id="msgModalTabContacts">Find Contacts</button>
            <button class="msg-modal-tab" onclick="switchMsgModalTab('group')" id="msgModalTabGroup">Create Group</button>
        </div>

        <!-- Contacts Tab -->
        <div class="msg-modal-body" id="msgModalContacts">
            <div class="msg-modal-search">
                <i class="fas fa-search"></i>
                <input type="text" id="msgModalSearch" placeholder="Search by name..." oninput="searchUsers(this.value)">
            </div>
            <div style="display:flex;align-items:center;margin:6px 0;gap:8px;color:#94a3b8;font-size:12px;">
                <span style="flex:1;height:1px;background:#e2e8f0;"></span>
                <span>OR</span>
                <span style="flex:1;height:1px;background:#e2e8f0;"></span>
            </div>
            <div class="msg-modal-search">
                <i class="fas fa-hashtag"></i>
                <input type="text" id="msgVirtualSearch" placeholder="Find by virtual number..." oninput="searchByVirtual(this.value)">
            </div>
            <div class="msg-modal-results" id="msgModalResults">
                <div class="msg-modal-empty">Type a name to search for users</div>
            </div>
        </div>

        <!-- Group Tab -->
        <div class="msg-modal-body" id="msgModalGroup" style="display:none;">
            <input type="text" class="msg-modal-input" id="msgGroupName" placeholder="Group name">
            <div class="msg-modal-search">
                <i class="fas fa-user-plus"></i>
                <input type="text" id="msgGroupSearch" placeholder="Add members..." oninput="searchGroupMembers(this.value)">
            </div>
            <div class="msg-modal-results" id="msgGroupSearchResults"></div>
            <div class="msg-group-members" id="msgGroupMembers">
                <div class="msg-modal-empty">No members selected</div>
            </div>
            <button class="msg-modal-btn" onclick="createGroup()">Create Group</button>
        </div>
    </div>
</div>

<!-- Chat Menu Dropdown -->
<div class="msg-dropdown-menu" id="msgChatMenu" style="display:none;">
    <div class="msg-dropdown-item" onclick="deleteCurrentChat()"><i class="fas fa-trash-alt"></i> Delete Chat</div>
    <div class="msg-dropdown-item" onclick="togglePinChat()"><i class="fas fa-thumbtack"></i> <span id="msgPinText">Pin Chat</span></div>
    <div class="msg-dropdown-item" onclick="markChatRead()"><i class="fas fa-check-double"></i> Mark as Read</div>
</div>

<!-- Attachment Menu -->
<div class="msg-dropdown-menu" id="msgAttachmentMenu" style="display:none;">
    <div class="msg-dropdown-item" onclick="sendImage()"><i class="fas fa-image" style="color:#10b981;"></i> Photo</div>
    <div class="msg-dropdown-item" onclick="sendDocument()"><i class="fas fa-file" style="color:#3b82f6;"></i> Document</div>
</div>

<!-- Group Info Modal -->
<div class="msg-modal-overlay" id="msgGroupInfoModal" onclick="if(event.target===this)closeGroupInfo()" style="display:none;">
    <div class="msg-modal msg-modal-lg">
        <div class="msg-modal-header">
            <h3 id="msgGroupInfoTitle">Group Info</h3>
            <button onclick="closeGroupInfo()" class="msg-modal-close">&times;</button>
        </div>
        <div class="msg-modal-body">
            <div id="msgGroupInfoContent"></div>
        </div>
    </div>
</div>

<!-- Reaction Picker -->
<div class="msg-reaction-picker" id="msgReactionPicker" style="display:none;">
    <span onclick="addReaction('❤️')">❤️</span>
    <span onclick="addReaction('👍')">👍</span>
    <span onclick="addReaction('😂')">😂</span>
    <span onclick="addReaction('😮')">😮</span>
    <span onclick="addReaction('😢')">😢</span>
    <span onclick="addReaction('🙏')">🙏</span>
</div>

<!-- File Input (hidden) -->
<input type="file" id="msgFileInput" style="display:none;" onchange="handleFileSelect(this)">
<input type="file" id="msgImageInput" accept="image/*" style="display:none;" onchange="handleImageSelect(this)">

<style>
/* ===== Messaging Layout ===== */
.messaging-wrapper {
    display: flex;
    height: min(760px, calc(100dvh - var(--header-height, 70px) - 150px));
    min-height: 420px;
    background: var(--bg);
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 4px 20px rgba(0,0,0,0.05);
    border: 1px solid var(--border-light);
}

/* ===== Conversation Panel (Left) ===== */
.msg-conv-panel {
    width: 360px;
    min-width: 360px;
    display: flex;
    flex-direction: column;
    border-right: 1px solid var(--border-light);
    background: white;
    min-height: 0;
}

.msg-conv-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border-light);
}

.msg-conv-header-left {
    display: flex;
    align-items: center;
    gap: 12px;
}

.msg-conv-avatar {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--primary-gradient, linear-gradient(135deg, #1d4ed8, #3b82f6));
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 16px;
}

.msg-conv-title {
    font-size: 20px;
    font-weight: 800;
    color: #1e293b;
    letter-spacing: -0.5px;
}

.msg-conv-subtitle {
    font-size: 11px;
    color: #94a3b8;
}

.msg-conv-header-actions {
    display: flex;
    gap: 4px;
}

.msg-icon-btn {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: none;
    background: transparent;
    color: #64748b;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
    font-size: 15px;
}

.msg-icon-btn:hover {
    background: #f1f5f9;
    color: #1d4ed8;
}

/* ===== Search ===== */
.msg-search-bar {
    display: flex;
    align-items: center;
    padding: 8px 16px;
    gap: 8px;
    border-bottom: 1px solid var(--border-light);
}

.msg-search-bar i {
    color: #94a3b8;
}

.msg-search-bar input {
    flex: 1;
    border: none;
    outline: none;
    font-size: 14px;
    color: #1e293b;
    background: transparent;
}

.msg-search-bar input::placeholder {
    color: #94a3b8;
}

/* ===== Tabs ===== */
.msg-tabs {
    display: flex;
    padding: 8px 16px;
    gap: 6px;
    border-bottom: 1px solid var(--border-light);
    background: #f8fafc;
}

.msg-tab {
    flex: 1;
    padding: 7px 8px;
    border: none;
    background: transparent;
    color: #64748b;
    font-size: 12px;
    font-weight: 600;
    border-radius: 8px;
    cursor: pointer;
    transition: all 0.2s;
    white-space: nowrap;
}

.msg-tab:hover {
    background: #e2e8f0;
}

.msg-tab.active {
    background: white;
    color: #1d4ed8;
    box-shadow: 0 1px 3px rgba(0,0,0,0.08);
}

/* ===== Conversation List ===== */
.msg-conv-list {
    flex: 1;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.msg-conv-list::-webkit-scrollbar {
    width: 4px;
}

.msg-conv-list::-webkit-scrollbar-thumb {
    background: #cbd5e0;
    border-radius: 2px;
}

.msg-conv-loading {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    color: #94a3b8;
    font-size: 14px;
}

.msg-spinner {
    width: 28px;
    height: 28px;
    border: 3px solid #e2e8f0;
    border-top-color: #1d4ed8;
    border-radius: 50%;
    animation: msgSpin 0.8s linear infinite;
}

@keyframes msgSpin { to { transform: rotate(360deg); } }

/* ===== Conversation Item ===== */
.msg-conv-item {
    display: flex;
    align-items: center;
    padding: 12px 16px;
    gap: 12px;
    cursor: pointer;
    transition: all 0.15s;
    border-bottom: 1px solid #f8fafc;
    position: relative;
}

.msg-conv-item:hover {
    background: #f8fafc;
}

.msg-conv-item.active {
    background: #eff6ff;
}

.msg-conv-item.pinned {
    border-left: 3px solid #1d4ed8;
}

.msg-conv-item-avatar {
    width: 48px;
    height: 48px;
    min-width: 48px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 16px;
    color: white;
    position: relative;
}

.msg-conv-item-avatar.private { background: linear-gradient(135deg, #3b82f6, #1d4ed8); }
.msg-conv-item-avatar.group { background: linear-gradient(135deg, #8b5cf6, #6d28d9); }
.msg-conv-item-avatar.course { background: linear-gradient(135deg, #10b981, #059669); }

.msg-online-dot {
    position: absolute;
    bottom: 1px;
    right: 1px;
    width: 12px;
    height: 12px;
    border-radius: 50%;
    border: 2px solid white;
    background: #10b981;
}

.msg-conv-item-body {
    flex: 1;
    min-width: 0;
}

.msg-conv-item-name {
    font-size: 15px;
    font-weight: 600;
    color: #1e293b;
    display: flex;
    align-items: center;
    gap: 6px;
}

.msg-conv-item-name .pinned-icon {
    font-size: 11px;
    color: #1d4ed8;
}

.msg-conv-item-preview {
    font-size: 13px;
    color: #64748b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    margin-top: 2px;
}

.msg-conv-item-preview .status-icon {
    font-size: 11px;
    margin-right: 3px;
}

.msg-conv-item-time {
    font-size: 11px;
    color: #94a3b8;
    white-space: nowrap;
    margin-left: auto;
    align-self: flex-start;
}

.msg-conv-item-unread {
    background: #1d4ed8;
    color: white;
    font-size: 10px;
    font-weight: 700;
    min-width: 18px;
    height: 18px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 9px;
    padding: 0 5px;
    box-shadow: 0 2px 6px rgba(29,78,216,0.3);
}

/* ===== Chat Panel (Right) ===== */
.msg-chat-panel {
    flex: 1;
    display: flex;
    flex-direction: column;
    background: #f8fafc;
    position: relative;
    min-width: 0;
    min-height: 0;
}

/* ===== Empty State ===== */
.msg-empty-state {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    color: #94a3b8;
}

.msg-empty-icon {
    width: 80px;
    height: 80px;
    border-radius: 50%;
    background: #eef2ff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 32px;
    color: #1d4ed8;
}

.msg-empty-state h3 {
    font-size: 18px;
    color: #1e293b;
    margin: 0;
}

.msg-empty-state p {
    margin: 0;
    font-size: 14px;
}

/* ===== Chat Header ===== */
.msg-chat-header {
    display: flex;
    align-items: center;
    padding: 12px 16px;
    gap: 12px;
    background: white;
    border-bottom: 1px solid var(--border-light);
    box-shadow: 0 1px 3px rgba(0,0,0,0.03);
    z-index: 2;
}

.msg-back-btn {
    display: none;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: none;
    background: transparent;
    color: #64748b;
    cursor: pointer;
    font-size: 18px;
    align-items: center;
    justify-content: center;
}

.msg-chat-avatar {
    width: 40px;
    height: 40px;
    min-width: 40px;
    border-radius: 50%;
    background: var(--primary-gradient, linear-gradient(135deg, #1d4ed8, #3b82f6));
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 16px;
}

.msg-chat-info {
    flex: 1;
    min-width: 0;
}

.msg-chat-name {
    font-size: 16px;
    font-weight: 700;
    color: #1e293b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.msg-chat-status {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 12px;
    color: #94a3b8;
}

.msg-status-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #cbd5e0;
}

.msg-status-dot.online { background: #10b981; }
.msg-status-dot.offline { background: #cbd5e0; }

.msg-chat-actions {
    display: flex;
    gap: 2px;
}

/* ===== Messages Area ===== */
.msg-messages-area {
    flex: 1;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    position: relative;
    min-height: 0;
}

.msg-load-more {
    text-align: center;
    padding: 10px;
}

.msg-load-more-btn {
    padding: 6px 16px;
    border: 1px solid #e2e8f0;
    background: white;
    border-radius: 20px;
    font-size: 12px;
    color: #64748b;
    cursor: pointer;
    transition: all 0.2s;
}

.msg-load-more-btn:hover {
    background: #f1f5f9;
}

.msg-messages-container {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 20px 16px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    overscroll-behavior: contain;
}

.msg-messages-container::-webkit-scrollbar {
    width: 4px;
}

.msg-messages-container::-webkit-scrollbar-thumb {
    background: #cbd5e0;
    border-radius: 2px;
}

/* ===== Message Bubbles ===== */
.msg-bubble-wrapper {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    max-width: 75%;
    animation: msgFadeIn 0.2s ease;
}

@keyframes msgFadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}

.msg-bubble-wrapper.sent {
    align-self: flex-end;
    flex-direction: row-reverse;
}

.msg-bubble-wrapper.got {
    align-self: flex-start;
}

.msg-bubble-avatar {
    width: 28px;
    height: 28px;
    min-width: 28px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 700;
    color: white;
    cursor: pointer;
}

.msg-bubble {
    padding: 8px 14px;
    border-radius: 18px;
    position: relative;
    word-wrap: break-word;
    box-shadow: 0 1px 2px rgba(0,0,0,0.05);
}

.msg-bubble-wrapper.sent .msg-bubble {
    background: #1d4ed8;
    color: white;
    border-bottom-right-radius: 4px;
}

.msg-bubble-wrapper.got .msg-bubble {
    background: white;
    color: #1e293b;
    border-bottom-left-radius: 4px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.08);
}

.msg-bubble-sender {
    font-size: 11px;
    font-weight: 700;
    color: #1d4ed8;
    margin-bottom: 2px;
}

.msg-bubble-text {
    font-size: 15px;
    line-height: 1.4;
}

.msg-bubble-meta {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 4px;
    margin-top: 2px;
}

.msg-bubble-time {
    font-size: 10px;
    color: inherit;
    opacity: 0.7;
}

.msg-bubble-status {
    font-size: 12px;
}

.msg-bubble-status.sent { color: inherit; opacity: 0.7; }
.msg-bubble-status.delivered { color: inherit; opacity: 0.7; }
.msg-bubble-status.read { color: #60a5fa; }

/* ===== Media Messages ===== */
.msg-media-image {
    max-width: 240px;
    max-height: 240px;
    border-radius: 12px;
    cursor: pointer;
    display: block;
}

.msg-media-file {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border-radius: 12px;
    background: rgba(255,255,255,0.1);
    min-width: 200px;
}

.msg-file-icon {
    font-size: 28px;
    color: #3b82f6;
}

.msg-file-info {
    flex: 1;
    min-width: 0;
}

.msg-file-name {
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.msg-file-size {
    font-size: 11px;
    opacity: 0.7;
}

/* ===== Date Separator ===== */
.msg-date-sep {
    text-align: center;
    padding: 12px 0;
    font-size: 12px;
    font-weight: 600;
    color: #94a3b8;
    position: relative;
}

.msg-date-sep span {
    background: #f1f5f9;
    padding: 4px 12px;
    border-radius: 10px;
}

/* ===== Typing Indicator ===== */
.msg-messages-typing {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 16px 10px;
    font-size: 12px;
    color: #64748b;
}

.msg-typing-dots {
    display: flex;
    gap: 3px;
}

.msg-typing-dots span {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #94a3b8;
    animation: msgTypingBounce 1.4s infinite ease-in-out both;
}

.msg-typing-dots span:nth-child(1) { animation-delay: 0s; }
.msg-typing-dots span:nth-child(2) { animation-delay: 0.16s; }
.msg-typing-dots span:nth-child(3) { animation-delay: 0.32s; }

@keyframes msgTypingBounce {
    0%, 80%, 100% { transform: scale(0.6); }
    40% { transform: scale(1); }
}

/* ===== Reply Preview ===== */
.msg-reply-preview {
    display: flex;
    align-items: center;
    padding: 8px 16px;
    gap: 12px;
    background: white;
    border-top: 1px solid var(--border-light);
    border-left: 3px solid #1d4ed8;
}

.msg-reply-content {
    flex: 1;
    min-width: 0;
}

.msg-reply-sender {
    font-size: 12px;
    font-weight: 700;
    color: #1d4ed8;
}

.msg-reply-text {
    font-size: 13px;
    color: #64748b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* ===== Input Area ===== */
.msg-input-area {
    display: flex;
    align-items: center;
    padding: 8px 12px;
    gap: 8px;
    background: white;
    border-top: 1px solid var(--border-light);
    position: relative;
    z-index: 3;
    flex: 0 0 auto;
    pointer-events: auto;
}

.msg-input-wrapper {
    flex: 1;
    display: flex;
    align-items: center;
    background: #f1f5f9;
    border-radius: 24px;
    padding: 2px 4px;
    gap: 2px;
}

.msg-input-btn {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    border: none;
    background: transparent;
    color: #64748b;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
    font-size: 16px;
}

.msg-input-btn:hover {
    background: #e2e8f0;
    color: #1d4ed8;
}

.msg-input {
    flex: 1;
    border: none;
    outline: none;
    padding: 8px 4px;
    font-size: 15px;
    color: #1e293b;
    background: transparent;
    min-width: 0;
    pointer-events: auto;
    touch-action: manipulation;
}

.msg-input::placeholder {
    color: #94a3b8;
}

.msg-send-btn {
    width: 42px;
    height: 42px;
    border-radius: 50%;
    border: none;
    background: #1d4ed8;
    color: white;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
    font-size: 16px;
    box-shadow: 0 4px 10px rgba(29,78,216,0.3);
    flex-shrink: 0;
}

.msg-send-btn:hover {
    transform: scale(1.05);
}

.msg-send-btn:disabled {
    background: #cbd5e0;
    box-shadow: none;
    cursor: not-allowed;
}

/* ===== Voice Recorder ===== */
.msg-voice-recorder {
    flex: 1;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6px 12px;
    background: #f1f5f9;
    border-radius: 24px;
}

.msg-voice-pulse {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #ef4444;
    animation: msgPulse 1s infinite;
}

@keyframes msgPulse {
    0%, 100% { transform: scale(1); opacity: 1; }
    50% { transform: scale(1.4); opacity: 0.7; }
}

.msg-voice-timer {
    font-size: 15px;
    font-weight: 700;
    color: #1e293b;
}

.msg-voice-hint {
    flex: 1;
    font-size: 12px;
    color: #94a3b8;
}

.msg-voice-cancel, .msg-voice-send {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    border: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
}

.msg-voice-cancel { background: #fef2f2; color: #ef4444; }
.msg-voice-send { background: #1d4ed8; color: white; }

/* ===== Emoji Picker ===== */
.msg-emoji-picker {
    position: absolute;
    bottom: 70px;
    left: 12px;
    background: white;
    border-radius: 16px;
    box-shadow: 0 8px 30px rgba(0,0,0,0.15);
    padding: 12px;
    z-index: 10;
    border: 1px solid var(--border-light);
}

.msg-emoji-grid {
    display: grid;
    grid-template-columns: repeat(8, 1fr);
    gap: 6px;
}

.msg-emoji-grid span {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    border-radius: 8px;
    font-size: 20px;
    transition: transform 0.15s;
}

.msg-emoji-grid span:hover {
    transform: scale(1.3);
    background: #f1f5f9;
}

/* ===== Dropdown Menu ===== */
.msg-dropdown-menu {
    position: absolute;
    top: 56px;
    right: 12px;
    background: white;
    border-radius: 14px;
    box-shadow: 0 8px 30px rgba(0,0,0,0.15);
    z-index: 10;
    border: 1px solid var(--border-light);
    overflow: hidden;
    min-width: 180px;
}

.msg-dropdown-item {
    padding: 12px 16px;
    font-size: 14px;
    color: #475569;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 10px;
    transition: background 0.15s;
}

.msg-dropdown-item:hover {
    background: #f1f5f9;
}

.msg-dropdown-item:first-child {
    border-bottom: 1px solid var(--border-light);
}

/* ===== Modals ===== */
.msg-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.5);
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    animation: msgFadeIn 0.15s ease;
}

.msg-modal {
    background: white;
    border-radius: 20px;
    width: 90%;
    max-width: 480px;
    max-height: 80vh;
    overflow-y: auto;
    box-shadow: 0 20px 60px rgba(0,0,0,0.3);
    animation: msgSlideUp 0.2s ease;
}

.msg-modal-lg {
    max-width: 560px;
}

@keyframes msgSlideUp {
    from { transform: translateY(20px); opacity: 0; }
    to { transform: translateY(0); opacity: 1; }
}

.msg-modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px 24px 12px;
}

.msg-modal-header h3 {
    margin: 0;
    font-size: 18px;
    font-weight: 700;
    color: #1e293b;
}

.msg-modal-close {
    background: none;
    border: none;
    font-size: 24px;
    cursor: pointer;
    color: #94a3b8;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.msg-modal-close:hover { background: #f1f5f9; }

.msg-modal-tabs {
    display: flex;
    padding: 0 24px;
    gap: 0;
    border-bottom: 2px solid #e2e8f0;
}

.msg-modal-tab {
    flex: 1;
    padding: 10px;
    border: none;
    background: none;
    font-weight: 600;
    font-size: 14px;
    color: #94a3b8;
    cursor: pointer;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    transition: all 0.2s;
}

.msg-modal-tab.active {
    color: #1d4ed8;
    border-bottom-color: #1d4ed8;
}

.msg-modal-body {
    padding: 16px 24px 24px;
}

.msg-modal-search {
    position: relative;
    margin-bottom: 12px;
}

.msg-modal-search i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 14px;
}

.msg-modal-search input {
    width: 100%;
    padding: 10px 14px 10px 36px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    font-size: 14px;
    outline: none;
    box-sizing: border-box;
    transition: border-color 0.2s;
}

.msg-modal-search input:focus {
    border-color: #1d4ed8;
}

.msg-modal-input {
    width: 100%;
    padding: 10px 14px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    font-size: 14px;
    outline: none;
    margin-bottom: 12px;
    box-sizing: border-box;
}

.msg-modal-input:focus {
    border-color: #1d4ed8;
}

.msg-modal-results {
    max-height: 260px;
    overflow-y: auto;
}

.msg-modal-empty {
    text-align: center;
    padding: 30px;
    color: #94a3b8;
    font-size: 14px;
}

.msg-modal-btn {
    width: 100%;
    padding: 12px;
    background: #1d4ed8;
    color: white;
    border: none;
    border-radius: 10px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    transition: opacity 0.2s;
    margin-top: 8px;
}

.msg-modal-btn:hover { opacity: 0.9; }

/* ===== Search Result Items ===== */
.msg-search-user {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 12px;
    border-radius: 10px;
    margin-bottom: 4px;
    background: #f8fafc;
    transition: background 0.15s;
}

.msg-search-user:hover {
    background: #f1f5f9;
}

.msg-search-user-info {
    flex: 1;
    min-width: 0;
}

.msg-search-user-name {
    font-weight: 600;
    font-size: 14px;
    color: #1e293b;
}

.msg-search-user-email {
    font-size: 12px;
    color: #94a3b8;
}

.msg-search-user-btn {
    padding: 6px 14px;
    background: #1d4ed8;
    color: white;
    border: none;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}

.msg-search-user-btn:hover { opacity: 0.85; }

/* ===== Group Members ===== */
.msg-group-members {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 8px;
    min-height: 36px;
}

.msg-group-member-tag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #e0e7ff;
    color: #3730a3;
    padding: 4px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 500;
}

.msg-group-member-tag button {
    background: none;
    border: none;
    cursor: pointer;
    color: #6366f1;
    font-size: 14px;
    padding: 0;
    margin-left: 2px;
}

/* ===== Reactions ===== */
.msg-reaction {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 2px 6px;
    border-radius: 10px;
    font-size: 12px;
    background: rgba(0,0,0,0.05);
    margin: 2px 2px 0 0;
    cursor: pointer;
}

.msg-reaction:hover {
    background: rgba(0,0,0,0.1);
}

.msg-reaction.active {
    background: rgba(29,78,216,0.1);
}

.msg-reaction-count {
    font-size: 10px;
    color: #64748b;
}

/* ===== Reaction Picker ===== */
.msg-reaction-picker {
    position: absolute;
    background: white;
    border-radius: 30px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.15);
    padding: 6px 10px;
    display: flex;
    gap: 4px;
    z-index: 10;
    border: 1px solid var(--border-light);
}

.msg-reaction-picker span {
    cursor: pointer;
    font-size: 22px;
    width: 34px;
    height: 34px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    transition: transform 0.15s;
}

.msg-reaction-picker span:hover {
    transform: scale(1.3);
    background: #f1f5f9;
}

/* ===== Group Info ===== */
.msg-group-info-section {
    padding: 16px;
    background: #f8fafc;
    border-radius: 12px;
    margin-bottom: 12px;
}

.msg-group-info-section h4 {
    margin: 0 0 8px;
    font-size: 14px;
    color: #1e293b;
}

.msg-group-member-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-bottom: 1px solid #f1f5f9;
}

.msg-group-member-item:last-child {
    border-bottom: none;
}

/* ===== Upload Progress ===== */
.msg-upload-progress {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 0;
    font-size: 11px;
    color: #64748b;
}

.msg-upload-bar {
    flex: 1;
    height: 4px;
    background: #e2e8f0;
    border-radius: 2px;
    overflow: hidden;
}

.msg-upload-bar-fill {
    height: 100%;
    background: #1d4ed8;
    border-radius: 2px;
    transition: width 0.3s;
}

/* ===== Responsive ===== */
@media (max-width: 1024px) {
    .messaging-wrapper {
        height: calc(100dvh - var(--header-height, 70px) - 120px);
        min-height: 420px;
        border-radius: 0;
    }
    .msg-conv-panel {
        width: 100%;
        min-width: 100%;
    }
    .msg-chat-panel {
        display: none;
        width: 100%;
    }
    .msg-chat-panel.show {
        display: flex;
    }
    .msg-back-btn {
        display: flex;
    }
    .msg-conv-panel.hide {
        display: none;
    }
}

@media (max-width: 640px) {
    .messaging-wrapper {
        height: calc(100dvh - var(--header-height, 70px) - 100px);
        min-height: 360px;
    }
    .msg-conv-header { padding: 12px 14px; }
    .msg-conv-item { padding: 10px 14px; }
    .msg-modal { width: 95%; }
    .msg-input-area {
        padding: 6px 8px;
        gap: 4px;
    }
    .msg-input-wrapper {
        padding: 2px 2px;
        gap: 0;
    }
    .msg-input-btn {
        width: 30px;
        height: 30px;
        font-size: 14px;
        flex-shrink: 0;
    }
    .msg-input-btn:nth-child(3),
    .msg-input-btn:nth-child(4) {
        display: none;
    }
    .msg-input {
        font-size: 14px;
        padding: 6px 2px;
        min-width: 40px;
    }
    .msg-send-btn {
        width: 36px;
        height: 36px;
        font-size: 14px;
        flex-shrink: 0;
    }
}
</style>

<script>
// ===== State =====
var Messaging = {
    conversations: [],
    filteredConversations: [],
    currentConvId: null,
    currentConv: null,
    currentFilter: 'all',
    messages: [],
    messagesById: {},
    isLoadingConversations: true,
    isSending: false,
    isLoadingMore: false,
    hasMoreMessages: true,
    pollInterval: null,
    typingTimeout: null,
    isReplying: false,
    replyTo: null,
    isRecording: false,
    mediaRecorder: null,
    recordingChunks: [],
    recordingStartTime: null,
    recordingTimer: null,
    nextLoadBefore: null,
    pinnedIds: JSON.parse(localStorage.getItem('msg_pinned') || '[]'),
    searchTimeout: null,
};

// ===== Initialization =====
document.addEventListener('DOMContentLoaded', function() {
    loadConversations();
    document.addEventListener('click', function(e) {
        document.getElementById('msgChatMenu').style.display = 'none';
        document.getElementById('msgAttachmentMenu').style.display = 'none';
        document.getElementById('msgEmojiPicker').style.display = 'none';
        document.getElementById('msgReactionPicker').style.display = 'none';
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey && document.activeElement === document.getElementById('msgInput')) {
            e.preventDefault();
            sendMessage();
        }
    });
});

// ===== Conversations =====
function loadConversations() {
    setLoading(true);
    fetch('../apis/messaging_conversations.php?user_id=<?= $userId ?>&role=student')
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            if (resp && resp.ok === false) {
                throw new Error(resp.message || 'The messaging service rejected this request.');
            }
            var data = resp.data || resp;
            var convs = data.conversations || [];
            Messaging.conversations = convs;
            Messaging.filteredConversations = convs;
            renderConversations();
            setLoading(false);
        })
        .catch(function(err) {
            console.error('Failed to load conversations:', err);
            setLoading(false);
            document.getElementById('msgConvList').innerHTML = '<div class="msg-modal-empty">Failed to load conversations: ' + escapeHtml(err.message || 'Please try again.') + ' <a href="#" onclick="loadConversations()">Retry</a></div>';
        });
}

function setLoading(isLoading) {
    Messaging.isLoadingConversations = isLoading;
    document.getElementById('msgConvLoading').style.display = isLoading ? 'flex' : 'none';
    if (!isLoading) {
        document.getElementById('msgConvList').style.display = 'block';
    }
}

function renderConversations() {
    var container = document.getElementById('msgConvList');
    var convs = Messaging.filteredConversations;

    // Sort: pinned first, then by last message time
    convs.sort(function(a, b) {
        var aPinned = Messaging.pinnedIds.indexOf(a.id) !== -1;
        var bPinned = Messaging.pinnedIds.indexOf(b.id) !== -1;
        if (aPinned && !bPinned) return -1;
        if (!aPinned && bPinned) return 1;
        var aTime = a.last_message_time || a.updated_at || 0;
        var bTime = b.last_message_time || b.updated_at || 0;
        return bTime.localeCompare(aTime);
    });

    if (convs.length === 0) {
        container.innerHTML = '<div class="msg-modal-empty"><i class="fas fa-comment-slash" style="font-size:32px;opacity:0.3;display:block;margin-bottom:12px;"></i>No conversations yet</div>';
        return;
    }

    var html = '';
    for (var i = 0; i < convs.length; i++) {
        var c = convs[i];
        var isPinned = Messaging.pinnedIds.indexOf(c.id) !== -1;
        var isActive = c.id === Messaging.currentConvId;
        var unread = parseInt(c.unread_count || 0);
        var type = c.type || 'private';
        var avatarClass = type === 'group' ? 'group' : (type === 'course' ? 'course' : 'private');
        var icon = type === 'group' ? 'fa-users' : (type === 'course' ? 'fa-graduation-cap' : 'fa-user');
        var time = formatConvTime(c.last_message_time || c.updated_at);
        var preview = escapeHtml(c.last_message || 'No messages yet');
        var title = c.title || 'Chat';
        var name = c.display_name || title;
        var statusIcon = getStatusIcon(c.last_message_status);

        html += '<div class="msg-conv-item' +
            (isActive ? ' active' : '') +
            (isPinned ? ' pinned' : '') +
            '" data-id="' + escapeHtml(c.id) +
            '" data-type="' + type +
            '" data-search="' + escapeHtml((name + ' ' + preview).toLowerCase()) +
            '" onclick="selectConversation(\'' + escapeHtml(c.id) + '\')">';
        html += '<div class="msg-conv-item-avatar ' + avatarClass + '"><i class="fas ' + icon + '"></i></div>';
        html += '<div class="msg-conv-item-body">';
        html += '<div class="msg-conv-item-name">' +
            (isPinned ? '<i class="fas fa-thumbtack pinned-icon"></i>' : '') +
            escapeHtml(name) + '</div>';
        html += '<div class="msg-conv-item-preview">' + statusIcon + escapeHtml(preview) + '</div>';
        html += '</div>';
        html += '<div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px;flex-shrink:0;">';
        html += '<div class="msg-conv-item-time">' + time + '</div>';
        if (unread > 0) html += '<div class="msg-conv-item-unread">' + Math.min(unread, 99) + '</div>';
        html += '</div></div>';
    }
    container.innerHTML = html;
}

function getStatusIcon(status) {
    if (status === 'read') return '<i class="fas fa-check-double msg-bubble-status read"></i> ';
    if (status === 'delivered') return '<i class="fas fa-check-double msg-bubble-status delivered"></i> ';
    if (status === 'sent') return '<i class="fas fa-check msg-bubble-status sent"></i> ';
    return '';
}

function formatConvTime(timeStr) {
    if (!timeStr) return '';
    var d = new Date(timeStr.replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    var now = new Date();
    var diff = now - d;
    if (diff < 86400000) return d.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
    if (diff < 172800000) return 'Yesterday';
    if (diff < 604800000) return d.toLocaleDateString([], {weekday:'short'});
    return d.toLocaleDateString([], {month:'short', day:'numeric'});
}

// ===== Filter & Search =====
function setMsgFilter(filter) {
    Messaging.currentFilter = filter;
    document.querySelectorAll('.msg-tab').forEach(function(t) {
        t.classList.toggle('active', t.getAttribute('data-filter') === filter);
    });
    applyFilters();
}

function filterConversations(q) {
    applyFilters(q);
}

function applyFilters(searchTerm) {
    var q = (searchTerm || document.getElementById('msgSearchInput').value || '').toLowerCase();
    var filter = Messaging.currentFilter;
    Messaging.filteredConversations = Messaging.conversations.filter(function(c) {
        var type = c.type || 'private';
        if (filter !== 'all' && type !== filter) return false;
        if (q) {
            var name = (c.title || c.display_name || '').toLowerCase();
            var lastMsg = (c.last_message || '').toLowerCase();
            if (name.indexOf(q) === -1 && lastMsg.indexOf(q) === -1) return false;
        }
        return true;
    });
    renderConversations();
}

function toggleMsgSearch() {
    var bar = document.getElementById('msgSearchBar');
    if (bar.style.display === 'none') {
        bar.style.display = 'flex';
        document.getElementById('msgSearchInput').focus();
    } else {
        bar.style.display = 'none';
        document.getElementById('msgSearchInput').value = '';
        applyFilters('');
    }
}

// ===== Select Conversation =====
function selectConversation(convId) {
    if (Messaging.currentConvId === convId) return;
    Messaging.currentConvId = convId;

    // Find the conversation data
    var conv = null;
    for (var i = 0; i < Messaging.conversations.length; i++) {
        if (Messaging.conversations[i].id === convId) {
            conv = Messaging.conversations[i];
            break;
        }
    }
    if (!conv) return;
    Messaging.currentConv = conv;

    // Update UI
    document.querySelectorAll('.msg-conv-item').forEach(function(el) {
        el.classList.toggle('active', el.getAttribute('data-id') === convId);
    });

    document.getElementById('msgEmptyState').style.display = 'none';
    document.getElementById('msgChatHeader').style.display = 'flex';
    document.getElementById('msgMessagesArea').style.display = 'flex';
    document.getElementById('msgInputArea').style.display = 'flex';
    document.getElementById('msgInput').disabled = false;

    var name = conv.display_name || conv.title || 'Chat';
    document.getElementById('msgChatName').textContent = name;
    document.getElementById('msgChatAvatar').textContent = name.charAt(0).toUpperCase();

    // Status
    var dot = document.getElementById('msgChatStatus').querySelector('.msg-status-dot');
    var statusText = document.getElementById('msgChatStatusText');
    if (conv.is_online) {
        dot.className = 'msg-status-dot online';
        statusText.textContent = 'Online';
    } else {
        dot.className = 'msg-status-dot offline';
        statusText.textContent = conv.type === 'course' ? 'Course Chat' : 'Offline';
    }

    // Mobile
    if (window.innerWidth <= 1024) {
        document.getElementById('msgConvPanel').classList.add('hide');
        document.getElementById('msgChatPanel').classList.add('show');
    }

    // Load messages
    Messaging.messages = [];
    Messaging.messagesById = {};
    Messaging.hasMoreMessages = true;
    Messaging.nextLoadBefore = null;
    document.getElementById('msgMessagesContainer').innerHTML = '';
    document.getElementById('msgLoadMore').style.display = 'none';
    loadMessages();

    // Poll for new messages
    if (Messaging.pollInterval) clearInterval(Messaging.pollInterval);
    Messaging.pollInterval = setInterval(pollMessages, 3000);

    // Mark as read
    markAsRead(convId);
}

function backToConversations() {
    Messaging.currentConvId = null;
    if (Messaging.pollInterval) clearInterval(Messaging.pollInterval);
    Messaging.pollInterval = null;
    document.getElementById('msgConvPanel').classList.remove('hide');
    document.getElementById('msgChatPanel').classList.remove('show');
}

// ===== Messages =====
function loadMessages() {
    var convId = Messaging.currentConvId;
    if (!convId) return;
    var url = '../apis/messaging_messages.php?conversation_id=' + encodeURIComponent(convId) +
        '&user_id=<?= $userId ?>&role=student&limit=50';
    if (Messaging.nextLoadBefore) url += '&before=' + encodeURIComponent(Messaging.nextLoadBefore);

    fetch(url)
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            var data = resp.data || resp;
            var msgs = data.messages || [];
            if (msgs.length > 0) {
                // Add messages
                for (var i = 0; i < msgs.length; i++) {
                    var msg = msgs[i];
                    if (!Messaging.messagesById[msg.id]) {
                        Messaging.messages.unshift(msg);
                        Messaging.messagesById[msg.id] = msg;
                    }
                }
                Messaging.hasMoreMessages = msgs.length >= 50;
                Messaging.nextLoadBefore = msgs[0].id;
            } else {
                Messaging.hasMoreMessages = false;
            }
            renderMessages();
        })
        .catch(function(err) { console.error('Load messages error:', err); });
}

function pollMessages() {
    var convId = Messaging.currentConvId;
    if (!convId) return;
    var url = '../apis/messaging_messages.php?conversation_id=' + encodeURIComponent(convId) +
        '&user_id=<?= $userId ?>&role=student&limit=20';

    fetch(url)
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            var data = resp.data || resp;
            var msgs = data.messages || [];
            var newMsg = false;
            for (var i = msgs.length - 1; i >= 0; i--) {
                var msg = msgs[i];
                if (!Messaging.messagesById[msg.id]) {
                    Messaging.messages.push(msg);
                    Messaging.messagesById[msg.id] = msg;
                    newMsg = true;
                }
            }
            if (newMsg) {
                renderMessages();
                scrollToBottom();
                markAsRead(convId);
            }
        })
        .catch(function() {});
}

function loadMoreMessages() {
    if (Messaging.isLoadingMore || !Messaging.hasMoreMessages) return;
    Messaging.isLoadingMore = true;
    document.getElementById('msgLoadMore').querySelector('.msg-load-more-btn').textContent = 'Loading...';
    loadMessages();
    Messaging.isLoadingMore = false;
    document.getElementById('msgLoadMore').querySelector('.msg-load-more-btn').textContent = 'Load older messages';
    if (!Messaging.hasMoreMessages) document.getElementById('msgLoadMore').style.display = 'none';
}

function renderMessages() {
    var container = document.getElementById('msgMessagesContainer');
    var msgs = Messaging.messages;
    if (msgs.length === 0) {
        container.innerHTML = '<div class="msg-date-sep"><span>No messages yet. Say hello!</span></div>';
        return;
    }

    var html = '';
    var lastDate = null;
    for (var i = msgs.length - 1; i >= 0; i--) {
        var msg = msgs[i];
        var msgDate = new Date(msg.timestamp || msg.sent_at || Date.now());
        var dateStr = msgDate.toDateString();

        // Date separator
        if (dateStr !== lastDate) {
            var displayDate = isToday(msgDate) ? 'Today' : (isYesterday(msgDate) ? 'Yesterday' : msgDate.toLocaleDateString([], { weekday:'long', month:'long', day:'numeric' }));
            html += '<div class="msg-date-sep"><span>' + displayDate + '</span></div>';
            lastDate = dateStr;
        }

        html += renderMessage(msg);
    }

    container.innerHTML = html;
    scrollToBottom();

    // Show/hide load more button
    document.getElementById('msgLoadMore').style.display = Messaging.hasMoreMessages ? 'block' : 'none';
}

function renderMessage(msg) {
    var isMe = msg.is_me === true || msg.isMe === true || msg.sender_id === '<?= $userId ?>';
    var time = formatMsgTime(msg.timestamp || msg.sent_at);
    var content = escapeHtml(msg.content || '');
    var senderName = msg.sender_display_name || msg.sender_name || '';
    var type = msg.type || 'text';
    var status = msg.status || 'sent';
    var statusClass = status === 'read' ? 'read' : (status === 'delivered' ? 'delivered' : 'sent');
    var statusIcon = isMe ? '<span class="msg-bubble-status ' + statusClass + '"><i class="fas ' +
        (status === 'read' ? 'fa-check-double' : (status === 'delivered' ? 'fa-check-double' : 'fa-check')) + '"></i></span>' : '';

    var reactions = '';
    if (msg.reactions && Object.keys(msg.reactions).length > 0) {
        for (var emoji in msg.reactions) {
            var count = msg.reactions[emoji].length;
            var hasReacted = msg.reactions[emoji].indexOf('<?= $userId ?>') !== -1;
            reactions += '<span class="msg-reaction' + (hasReacted ? ' active' : '') + '" onclick="toggleReaction(\'' + msg.id + '\', \'' + emoji + '\')">' + emoji + '<span class="msg-reaction-count">' + count + '</span></span>';
        }
    }

    var replyPreview = '';
    if (msg.reply_to || msg.replyContent) {
        replyPreview = '<div style="border-left:3px solid ' + (isMe ? 'rgba(255,255,255,0.5)' : '#1d4ed8') + ';padding-left:8px;margin-bottom:4px;font-size:12px;opacity:0.8;">' +
            '<div style="font-weight:600;">' + escapeHtml(msg.replyContent || '') + '</div></div>';
    }

    var forwarded = '';
    if (msg.forwarded_from) {
        forwarded = '<div style="font-size:11px;font-style:italic;opacity:0.7;margin-bottom:2px;"><i class="fas fa-forward"></i> Forwarded</div>';
    }

    // Media content
    var mediaHtml = '';
    if (type === 'image' && msg.media_url) {
        mediaHtml = '<img src="' + escapeHtml(msg.media_url) + '" class="msg-media-image" onclick="viewImage(\'' + escapeHtml(msg.media_url) + '\')" loading="lazy">';
    } else if (type === 'file' && msg.file_name) {
        mediaHtml = '<div class="msg-media-file"><i class="fas fa-file msg-file-icon"></i><div class="msg-file-info"><div class="msg-file-name">' + escapeHtml(msg.file_name) + '</div></div></div>';
    } else if (type === 'voice' && msg.media_url) {
        mediaHtml = '<div style="display:flex;align-items:center;gap:8px;"><i class="fas fa-play-circle" style="font-size:24px;cursor:pointer;" onclick="playVoice(\'' + escapeHtml(msg.media_url) + '\')"></i><div style="width:80px;height:30px;background:rgba(0,0,0,0.1);border-radius:15px;position:relative;overflow:hidden;"><div class="msg-voice-wave"></div></div>';
        if (msg.audio_duration) mediaHtml += '<span style="font-size:11px;">' + msg.audio_duration + 's</span>';
        mediaHtml += '</div>';
    }

    var showAvatar = !isMe && (Messaging.currentConv && Messaging.currentConv.type !== 'private');

    return '<div class="msg-bubble-wrapper ' + (isMe ? 'sent' : 'got') + '" data-id="' + escapeHtml(msg.id) +
        '" oncontextmenu="showMessageActions(event, \'' + escapeHtml(msg.id) + '\')">' +
        (showAvatar ? '<div class="msg-bubble-avatar" style="background:#1d4ed8;">' + (senderName.charAt(0).toUpperCase() || '?') + '</div>' : '') +
        '<div><div class="msg-bubble">' +
        (showAvatar ? '<div class="msg-bubble-sender">' + escapeHtml(senderName || 'User') + '</div>' : '') +
        forwarded +
        replyPreview +
        mediaHtml +
        (content && type !== 'image' ? '<div class="msg-bubble-text">' + content + '</div>' : '') +
        '<div class="msg-bubble-meta">' +
        '<span class="msg-bubble-time">' + time + '</span>' +
        statusIcon +
        '</div>' +
        '</div>' +
        (reactions ? '<div style="margin-top:2px;">' + reactions + '</div>' : '') +
        '</div></div>';
}

function formatMsgTime(timeStr) {
    if (!timeStr) return '';
    var d = new Date(timeStr.replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    return d.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
}

function isToday(d) {
    var now = new Date();
    return d.getDate() === now.getDate() && d.getMonth() === now.getMonth() && d.getFullYear() === now.getFullYear();
}

function isYesterday(d) {
    var yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);
    return d.getDate() === yesterday.getDate() && d.getMonth() === yesterday.getMonth() && d.getFullYear() === yesterday.getFullYear();
}

function scrollToBottom() {
    var container = document.getElementById('msgMessagesContainer');
    requestAnimationFrame(function() {
        container.scrollTop = container.scrollHeight;
    });
}

// ===== Send Message =====
function sendMessage() {
    var input = document.getElementById('msgInput');
    var content = input.value.trim();
    if (!content || Messaging.isSending || !Messaging.currentConvId) return;
    Messaging.isSending = true;

    var formData = new FormData();
    formData.append('conversation_id', Messaging.currentConvId);
    formData.append('sender_id', '<?= $userId ?>');
    formData.append('sender_name', '<?= htmlspecialchars($firstName) ?>');
    formData.append('content', content);
    if (Messaging.isReplying && Messaging.replyTo) {
        formData.append('reply_to', Messaging.replyTo.id);
    }

    fetch('../apis/messaging_send.php', {
        method: 'POST',
        body: formData
    })
    .then(function(r) { return r.json(); })
    .then(function(resp) {
        Messaging.isSending = false;
        if (resp.ok && resp.data) {
            input.value = '';
            cancelReply();
            // Add sent message optimistically
            var sentMsg = resp.data;
            sentMsg.is_me = true;
            sentMsg.timestamp = sentMsg.timestamp || new Date().toISOString();
            if (!Messaging.messagesById[sentMsg.message_id || sentMsg.id]) {
                Messaging.messages.push(sentMsg);
                Messaging.messagesById[sentMsg.message_id || sentMsg.id] = sentMsg;
                renderMessages();
            }
            // Refresh conversations
            refreshConversations();
        } else {
            alert('Failed to send message');
        }
    })
    .catch(function() {
        Messaging.isSending = false;
        alert('Network error sending message');
    });
}

function refreshConversations() {
    fetch('../apis/messaging_conversations.php?user_id=<?= $userId ?>&role=student')
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            var data = resp.data || resp;
            Messaging.conversations = data.conversations || [];
            applyFilters();
        })
        .catch(function() {});
}

// ===== Mark as Read =====
function markAsRead(convId) {
    if (!convId) return;
    var formData = new FormData();
    formData.append('conversation_id', convId);
    formData.append('user_id', '<?= $userId ?>');
    formData.append('role', 'student');
    fetch('../apis/messaging_mark_read.php', { method: 'POST', body: formData }).catch(function() {});
}

// ===== Typing =====
document.getElementById('msgInput').addEventListener('input', function() {
    if (Messaging.typingTimeout) clearTimeout(Messaging.typingTimeout);
    Messaging.typingTimeout = setTimeout(function() {
        Messaging.typingTimeout = null;
    }, 2000);
});

// ===== Reply =====
function showMessageActions(event, msgId) {
    event.preventDefault();
    var msg = Messaging.messagesById[msgId];
    if (!msg) return;
    var menu = document.getElementById('msgAttachmentMenu');
    menu.style.display = 'none';
    // Show custom context menu
    var x = event.clientX;
    var y = event.clientY;
    var ctxMenu = document.createElement('div');
    ctxMenu.className = 'msg-dropdown-menu';
    ctxMenu.style.position = 'fixed';
    ctxMenu.style.top = Math.min(y, window.innerHeight - 200) + 'px';
    ctxMenu.style.left = Math.min(x, window.innerWidth - 200) + 'px';
    ctxMenu.style.zIndex = '100';
    ctxMenu.id = 'msgContextMenu';
    ctxMenu.innerHTML =
        '<div class="msg-dropdown-item" onclick="replyToMessage(\'' + msgId + '\'); removeContextMenu();"><i class="fas fa-reply"></i> Reply</div>' +
        '<div class="msg-dropdown-item" onclick="deleteMessage(\'' + msgId + '\'); removeContextMenu();"><i class="fas fa-trash-alt" style="color:#ef4444;"></i> Delete</div>';
    document.body.appendChild(ctxMenu);
    document.addEventListener('click', removeContextMenu, { once: true });
}

function removeContextMenu() {
    var el = document.getElementById('msgContextMenu');
    if (el) el.remove();
}

function replyToMessage(msgId) {
    var msg = Messaging.messagesById[msgId];
    if (!msg) return;
    Messaging.isReplying = true;
    Messaging.replyTo = msg;
    document.getElementById('msgReplyPreview').style.display = 'flex';
    document.getElementById('msgReplySender').textContent = 'Replying to ' + (msg.sender_display_name || msg.sender_name || 'User');
    document.getElementById('msgReplyText').textContent = msg.content || 'Media message';
    document.getElementById('msgInput').focus();
}

function cancelReply() {
    Messaging.isReplying = false;
    Messaging.replyTo = null;
    document.getElementById('msgReplyPreview').style.display = 'none';
}

// ===== Delete Message =====
function deleteMessage(msgId) {
    if (!confirm('Delete this message?')) return;
    // Remove from local display
    Messaging.messages = Messaging.messages.filter(function(m) { return m.id !== msgId; });
    delete Messaging.messagesById[msgId];
    renderMessages();
}

// ===== Reactions =====
function toggleReaction(msgId, emoji) {
    var msg = Messaging.messagesById[msgId];
    if (!msg) return;
    if (!msg.reactions) msg.reactions = {};
    if (!msg.reactions[emoji]) msg.reactions[emoji] = [];
    var idx = msg.reactions[emoji].indexOf('<?= $userId ?>');
    if (idx !== -1) {
        msg.reactions[emoji].splice(idx, 1);
        if (msg.reactions[emoji].length === 0) delete msg.reactions[emoji];
    } else {
        msg.reactions[emoji].push('<?= $userId ?>');
    }
    renderMessages();
}

// ===== Emoji =====
function showEmojiPicker() {
    var picker = document.getElementById('msgEmojiPicker');
    picker.style.display = picker.style.display === 'none' ? 'block' : 'none';
}

function insertEmoji(emoji) {
    var input = document.getElementById('msgInput');
    input.value += emoji;
    input.focus();
    document.getElementById('msgEmojiPicker').style.display = 'none';
}

// ===== Image/File Upload =====
function showAttachmentMenu() {
    var menu = document.getElementById('msgAttachmentMenu');
    menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
}

function sendImage() {
    document.getElementById('msgImageInput').click();
    document.getElementById('msgAttachmentMenu').style.display = 'none';
}

function sendDocument() {
    document.getElementById('msgFileInput').click();
    document.getElementById('msgAttachmentMenu').style.display = 'none';
}

function handleImageSelect(input) {
    if (!input.files || !input.files[0] || !Messaging.currentConvId) return;
    uploadFile(input.files[0], 'image');
    input.value = '';
}

function handleFileSelect(input) {
    if (!input.files || !input.files[0] || !Messaging.currentConvId) return;
    uploadFile(input.files[0], 'file');
    input.value = '';
}

function uploadFile(file, type) {
    var formData = new FormData();
    formData.append('conversation_id', Messaging.currentConvId);
    formData.append('sender_id', '<?= $userId ?>');
    formData.append('sender_name', '<?= htmlspecialchars($firstName) ?>');
    formData.append('content', file.name);
    formData.append('type', type);
    formData.append('file', file);

    fetch('../apis/messaging_send.php', {
        method: 'POST',
        body: formData
    })
    .then(function(r) { return r.json(); })
    .then(function(resp) {
        if (resp.ok) {
            refreshConversations();
            setTimeout(function() { loadMessages(); }, 500);
        } else {
            alert('Upload failed');
        }
    })
    .catch(function() { alert('Upload error'); });
}

function openCamera() {
    var input = document.getElementById('msgImageInput');
    input.setAttribute('capture', 'environment');
    input.click();
    input.removeAttribute('capture');
}

// ===== Voice Recording =====
function showVoiceRecorder() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        alert('Voice recording is not supported in this browser');
        return;
    }
    document.getElementById('msgVoiceRecorder').style.display = 'flex';
    document.getElementById('msgInput').disabled = true;
    document.getElementById('msgSendBtn').style.display = 'none';
    document.getElementById('msgVoiceBtn').style.display = 'none';
    Messaging.isRecording = true;
    Messaging.recordingChunks = [];
    Messaging.recordingStartTime = Date.now();

    // Start timer
    if (Messaging.recordingTimer) clearInterval(Messaging.recordingTimer);
    Messaging.recordingTimer = setInterval(function() {
        var elapsed = Math.floor((Date.now() - Messaging.recordingStartTime) / 1000);
        var mins = String(Math.floor(elapsed / 60)).padStart(2, '0');
        var secs = String(elapsed % 60).padStart(2, '0');
        document.getElementById('msgVoiceTimer').textContent = mins + ':' + secs;
    }, 1000);

    navigator.mediaDevices.getUserMedia({ audio: true })
        .then(function(stream) {
            Messaging.mediaRecorder = new MediaRecorder(stream);
            Messaging.mediaRecorder.ondataavailable = function(e) {
                if (e.data.size > 0) Messaging.recordingChunks.push(e.data);
            };
            Messaging.mediaRecorder.start();
        })
        .catch(function() {
            cancelVoiceRecording();
        });
}

function cancelVoiceRecording() {
    if (Messaging.mediaRecorder && Messaging.mediaRecorder.state !== 'inactive') {
        Messaging.mediaRecorder.stop();
        Messaging.mediaRecorder.stream.getTracks().forEach(function(t) { t.stop(); });
    }
    resetVoiceUI();
}

function sendVoiceRecording() {
    if (!Messaging.mediaRecorder || Messaging.recordingChunks.length === 0) {
        cancelVoiceRecording();
        return;
    }
    if (Messaging.mediaRecorder.state !== 'inactive') {
        Messaging.mediaRecorder.stop();
        Messaging.mediaRecorder.stream.getTracks().forEach(function(t) { t.stop(); });
    }
    // Create blob and upload
    var blob = new Blob(Messaging.recordingChunks, { type: 'audio/webm' });
    var file = new File([blob], 'voice_' + Date.now() + '.webm', { type: 'audio/webm' });

    var formData = new FormData();
    formData.append('conversation_id', Messaging.currentConvId);
    formData.append('sender_id', '<?= $userId ?>');
    formData.append('sender_name', '<?= htmlspecialchars($firstName) ?>');
    formData.append('content', 'Voice note');
    formData.append('type', 'voice');
    formData.append('file', file);

    resetVoiceUI();

    fetch('../apis/messaging_send.php', {
        method: 'POST',
        body: formData
    })
    .then(function(r) { return r.json(); })
    .then(function(resp) {
        if (resp.ok) {
            refreshConversations();
            setTimeout(function() { loadMessages(); }, 500);
        }
    })
    .catch(function() {});
}

function resetVoiceUI() {
    Messaging.isRecording = false;
    Messaging.mediaRecorder = null;
    Messaging.recordingChunks = [];
    if (Messaging.recordingTimer) clearInterval(Messaging.recordingTimer);
    document.getElementById('msgVoiceRecorder').style.display = 'none';
    document.getElementById('msgInput').disabled = false;
    document.getElementById('msgSendBtn').style.display = 'flex';
    document.getElementById('msgVoiceBtn').style.display = 'flex';
}

// ===== View Image =====
function viewImage(url) {
    window.open(url, '_blank');
}

// ===== Play Voice =====
function playVoice(url) {
    var audio = new Audio(url);
    audio.play().catch(function() {});
}

// ===== Chat Actions =====
function showChatMenu() {
    var menu = document.getElementById('msgChatMenu');
    menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
    var pinText = document.getElementById('msgPinText');
    if (Messaging.currentConv && Messaging.pinnedIds.indexOf(Messaging.currentConv.id) !== -1) {
        pinText.textContent = 'Unpin Chat';
    } else {
        pinText.textContent = 'Pin Chat';
    }
}

function deleteCurrentChat() {
    if (!Messaging.currentConvId || !confirm('Delete this conversation?')) return;
    var formData = new FormData();
    formData.append('conversation_id', Messaging.currentConvId);
    formData.append('user_id', '<?= $userId ?>');
    fetch('../apis/messaging_delete_chat.php', { method: 'POST', body: formData })
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            if (resp.ok) {
                backToConversations();
                Messaging.conversations = Messaging.conversations.filter(function(c) { return c.id !== Messaging.currentConvId; });
                applyFilters();
            }
        })
        .catch(function() {});
    document.getElementById('msgChatMenu').style.display = 'none';
}

function togglePinChat() {
    if (!Messaging.currentConv) return;
    var id = Messaging.currentConv.id;
    var idx = Messaging.pinnedIds.indexOf(id);
    if (idx !== -1) {
        Messaging.pinnedIds.splice(idx, 1);
    } else {
        Messaging.pinnedIds.push(id);
    }
    localStorage.setItem('msg_pinned', JSON.stringify(Messaging.pinnedIds));
    renderConversations();
    document.getElementById('msgChatMenu').style.display = 'none';
}

function markChatRead() {
    if (Messaging.currentConvId) markAsRead(Messaging.currentConvId);
    document.getElementById('msgChatMenu').style.display = 'none';
}

// ===== Group Info =====
function showGroupInfo() {
    if (!Messaging.currentConv) return;
    var conv = Messaging.currentConv;
    document.getElementById('msgGroupInfoTitle').textContent = conv.display_name || conv.title || 'Info';
    var content = '<div class="msg-group-info-section">' +
        '<h4><i class="fas fa-info-circle"></i> ' + (conv.title || 'Chat') + '</h4>' +
        '<p style="font-size:13px;color:#64748b;">Type: ' + (conv.type || 'private') + '</p>';
    if (conv.description) content += '<p style="font-size:13px;color:#64748b;">' + escapeHtml(conv.description) + '</p>';
    content += '</div>';
    content += '<div class="msg-group-info-section"><h4>Members</h4><div id="msgGroupMembersList">Loading...</div></div>';
    document.getElementById('msgGroupInfoContent').innerHTML = content;
    document.getElementById('msgGroupInfoModal').style.display = 'flex';
    document.getElementById('msgChatMenu').style.display = 'none';

    // Load members
    fetch('../apis/messaging_group_members.php?group_id=' + encodeURIComponent(conv.id) + '&user_id=<?= $userId ?>&role=student')
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            var data = resp.data || resp;
            var members = data.members || [];
            var html = '';
            for (var i = 0; i < members.length; i++) {
                var m = members[i];
                var name = m.display_name || m.full_name || m.name || 'User';
                html += '<div class="msg-group-member-item"><div class="msg-bubble-avatar" style="background:#1d4ed8;">' + name.charAt(0).toUpperCase() + '</div><div><div style="font-weight:600;font-size:14px;">' + escapeHtml(name) + '</div><div style="font-size:12px;color:#94a3b8;">' + escapeHtml(m.role || 'member') + '</div></div></div>';
            }
            document.getElementById('msgGroupMembersList').innerHTML = html || '<div class="msg-modal-empty">No members</div>';
        })
        .catch(function() {
            document.getElementById('msgGroupMembersList').innerHTML = '<div class="msg-modal-empty">Failed to load</div>';
        });
}

function closeGroupInfo() {
    document.getElementById('msgGroupInfoModal').style.display = 'none';
}

// ===== New Chat Modal =====
function showNewChatModal() {
    document.getElementById('newChatModal').style.display = 'flex';
    document.getElementById('msgModalSearch').value = '';
    document.getElementById('msgVirtualSearch').value = '';
    document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Type a name to search</div>';
    setTimeout(function() { document.getElementById('msgModalSearch').focus(); }, 200);
}

function closeNewChatModal() {
    document.getElementById('newChatModal').style.display = 'none';
    Messaging.ncSelectedMembers = [];
    document.getElementById('msgGroupMembers').innerHTML = '<div class="msg-modal-empty">No members selected</div>';
    document.getElementById('msgGroupName').value = '';
    document.getElementById('msgGroupSearch').value = '';
    document.getElementById('msgGroupSearchResults').innerHTML = '';
    document.getElementById('msgModalSearch').value = '';
    document.getElementById('msgVirtualSearch').value = '';
    document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Type a name to search for users</div>';
}

Messaging.ncSelectedMembers = [];

function switchMsgModalTab(tab) {
    document.querySelectorAll('.msg-modal-tab').forEach(function(t) { t.classList.remove('active'); });
    if (tab === 'contacts') {
        document.getElementById('msgModalTabContacts').classList.add('active');
        document.getElementById('msgModalContacts').style.display = '';
        document.getElementById('msgModalGroup').style.display = 'none';
    } else {
        document.getElementById('msgModalTabGroup').classList.add('active');
        document.getElementById('msgModalContacts').style.display = 'none';
        document.getElementById('msgModalGroup').style.display = '';
    }
}

// ===== Search Users =====
function searchUsers(q) {
    clearTimeout(Messaging.searchTimeout);
    if (q.length < 2) {
        document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Type at least 2 characters</div>';
        return;
    }
    Messaging.searchTimeout = setTimeout(function() {
        fetch('../apis/messaging_search_contacts.php?q=' + encodeURIComponent(q) + '&user_id=<?= $userId ?>&role=student')
            .then(function(r) { return r.json(); })
            .then(function(resp) {
                var data = resp.data || resp;
                var users = data.contacts || data.users || [];
                var container = document.getElementById('msgModalResults');
                if (users.length > 0) {
                    container.innerHTML = users.map(function(u) {
                        var name = u.display_name || u.full_name || (u.first_name + ' ' + u.last_name) || 'User';
                        var vn = u.virtual_number || u.virtual_id || '';
                        var id = u.id || u.user_id || '';
                        return '<div class="msg-search-user">' +
                            '<div class="msg-search-user-info">' +
                            '<div class="msg-search-user-name">' + escapeHtml(name) + '</div>' +
                            '<div class="msg-search-user-email">' + (vn ? '#' + escapeHtml(vn) : '') + '</div></div>' +
                            '<button class="msg-search-user-btn" onclick="startPrivateChat(\'' + escapeHtml(id) + '\')"><i class="fas fa-comment"></i> Chat</button></div>';
                    }).join('');
                } else {
                    container.innerHTML = '<div class="msg-modal-empty">No users found</div>';
                }
            })
            .catch(function() {
                document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Search error</div>';
            });
    }, 300);
}

// ===== Search by Virtual Number =====
function searchByVirtual(v) {
    clearTimeout(Messaging.virtualSearchTimeout);
    v = v.trim();
    if (v.length < 2) {
        document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Type a virtual number</div>';
        return;
    }
    Messaging.virtualSearchTimeout = setTimeout(function() {
        fetch('../apis/messaging_search_contacts.php?by_virtual=1&q=' + encodeURIComponent(v) + '&user_id=<?= $userId ?>&role=student')
            .then(function(r) { return r.json(); })
            .then(function(resp) {
                var data = resp.data || resp;
                var users = data.contacts || data.users || [];
                var container = document.getElementById('msgModalResults');
                if (users.length > 0) {
                    container.innerHTML = users.map(function(u) {
                        var name = u.display_name || u.full_name || (u.first_name + ' ' + u.last_name) || 'User';
                        var vn = u.virtual_number || u.virtual_id || '';
                        var id = u.id || u.user_id || '';
                        return '<div class="msg-search-user">' +
                            '<div class="msg-search-user-info">' +
                            '<div class="msg-search-user-name">' + escapeHtml(name) + '</div>' +
                            '<div class="msg-search-user-email">' + (vn ? '#' + escapeHtml(vn) : '') + '</div></div>' +
                            '<button class="msg-search-user-btn" onclick="startPrivateChat(\'' + escapeHtml(id) + '\')"><i class="fas fa-comment"></i> Chat</button></div>';
                    }).join('');
                } else {
                    container.innerHTML = '<div class="msg-modal-empty">No user found with that virtual number</div>';
                }
            })
            .catch(function() {
                document.getElementById('msgModalResults').innerHTML = '<div class="msg-modal-empty">Search error</div>';
            });
    }, 300);
}

function startPrivateChat(targetId) {
    var formData = new FormData();
    formData.append('creator_id', '<?= $userId ?>');
    formData.append('creator_name', '<?= htmlspecialchars($firstName) ?>');
    formData.append('creator_role', 'student');
    formData.append('title', '');
    formData.append('type', 'private');
    formData.append('participant_ids[]', targetId);

    fetch('../apis/messaging_create_conversation.php', {
        method: 'POST',
        body: formData
    })
    .then(function(r) { return r.json(); })
    .then(function(resp) {
        var data = resp.data || resp;
        if (resp.ok || data.conversation || data.conversation_id) {
            closeNewChatModal();
            refreshConversations();
            var convId = (data.conversation && data.conversation.id) || data.conversation_id;
            if (convId) {
                setTimeout(function() { selectConversation(convId); }, 500);
            }
        } else {
            alert(resp.message || 'Error creating conversation');
        }
    })
    .catch(function() { alert('Network error'); });
}

// ===== Group Members Search =====
function searchGroupMembers(q) {
    if (q.length < 2) { document.getElementById('msgGroupSearchResults').innerHTML = ''; return; }
    fetch('../apis/messaging_search_contacts.php?q=' + encodeURIComponent(q) + '&user_id=<?= $userId ?>&role=student')
        .then(function(r) { return r.json(); })
        .then(function(resp) {
            var data = resp.data || resp;
            var users = data.contacts || data.users || [];
            var selectedIds = new Set(Messaging.ncSelectedMembers.map(function(m) { return m.id; }));
            var container = document.getElementById('msgGroupSearchResults');
            container.innerHTML = users
                .filter(function(u) {
                    var id = u.id || u.user_id || '';
                    return !selectedIds.has(id);
                })
                .map(function(u) {
                    var name = u.display_name || u.full_name || (u.first_name + ' ' + u.last_name) || 'User';
                    var vn = u.virtual_number || u.virtual_id || '';
                    var id = u.id || u.user_id || '';
                    return '<div class="msg-search-user">' +
                        '<div class="msg-search-user-info">' +
                        '<div class="msg-search-user-name">' + escapeHtml(name) + '</div>' +
                        '<div class="msg-search-user-email">' + (vn ? '#' + escapeHtml(vn) : '') + '</div></div>' +
                        '<button class="msg-search-user-btn" onclick="addGroupMember(\'' + escapeHtml(id) + '\', \'' + escapeHtml(name) + '\')">Add</button></div>';
                }).join('');
        })
        .catch(function() {});
}

function addGroupMember(id, name) {
    if (Messaging.ncSelectedMembers.find(function(m) { return m.id === id; })) return;
    Messaging.ncSelectedMembers.push({ id: id, name: name });
    renderGroupMembers();
    document.getElementById('msgGroupSearchResults').innerHTML = '';
    document.getElementById('msgGroupSearch').value = '';
}

function renderGroupMembers() {
    var container = document.getElementById('msgGroupMembers');
    if (Messaging.ncSelectedMembers.length === 0) {
        container.innerHTML = '<div class="msg-modal-empty">No members selected</div>';
        return;
    }
    container.innerHTML = Messaging.ncSelectedMembers.map(function(m) {
        return '<span class="msg-group-member-tag">' + escapeHtml(m.name) +
            '<button onclick="removeGroupMember(\'' + escapeHtml(m.id) + '\')">&times;</button></span>';
    }).join('');
}

function removeGroupMember(id) {
    Messaging.ncSelectedMembers = Messaging.ncSelectedMembers.filter(function(m) { return m.id !== id; });
    renderGroupMembers();
}

function createGroup() {
    var name = document.getElementById('msgGroupName').value.trim();
    if (!name) { alert('Please enter a group name'); return; }
    if (Messaging.ncSelectedMembers.length === 0) { alert('Add at least one member'); return; }

    var formData = new FormData();
    formData.append('creator_id', '<?= $userId ?>');
    formData.append('creator_name', '<?= htmlspecialchars($firstName) ?>');
    formData.append('group_name', name);
    formData.append('is_public', '0');
    Messaging.ncSelectedMembers.forEach(function(m) { formData.append('member_ids[]', m.id); });

    fetch('../apis/messaging_create_group.php', {
        method: 'POST',
        body: formData
    })
    .then(function(r) { return r.json(); })
    .then(function(resp) {
        var data = resp.data || resp;
        if (resp.ok || data.success || data.conversation) {
            closeNewChatModal();
            refreshConversations();
            var convId = (data.conversation && data.conversation.id) || data.conversation_id;
            if (convId) {
                setTimeout(function() { selectConversation(convId); }, 500);
            }
        } else {
            alert(resp.message || 'Error creating group');
        }
    })
    .catch(function() { alert('Network error'); });
}

// ===== Utility =====
function escapeHtml(str) {
    if (!str) return '';
    var div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}
</script>
