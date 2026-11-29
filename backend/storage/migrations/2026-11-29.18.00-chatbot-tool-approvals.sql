CREATE TABLE IF NOT EXISTS featherpanel_chatbot_tool_approvals (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    conversation_id INT NOT NULL,
    tool VARCHAR(80) NOT NULL,
    target VARCHAR(255) NOT NULL,
    status ENUM('pending','executing','succeeded','failed','rejected','expired') NOT NULL DEFAULT 'pending',
    payload MEDIUMTEXT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX chatbot_approval_conversation_idx (conversation_id, created_at),
    INDEX chatbot_approval_expiry_idx (status, expires_at),
    CONSTRAINT chatbot_approval_conversation_fk FOREIGN KEY (conversation_id)
        REFERENCES featherpanel_chatbot_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
