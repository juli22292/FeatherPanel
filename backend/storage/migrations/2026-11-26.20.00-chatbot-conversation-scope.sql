-- Isolate chatbot conversations by product surface (server / VDS / WebSpace / dashboard).
ALTER TABLE `featherpanel_chatbot_conversations`
	ADD COLUMN `scope` ENUM('server', 'vds', 'webspace', 'dashboard', 'legacy') NOT NULL DEFAULT 'legacy' AFTER `user_uuid`,
	ADD KEY `conversations_user_scope_index` (`user_uuid`, `scope`);

-- Previous ServerPanel versions did not record the conversation surface.
ALTER TABLE featherpanel_chatbot_conversations ALTER COLUMN scope SET DEFAULT 'server';
