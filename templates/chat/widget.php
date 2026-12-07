<div class="mms-ai-chat" id="mms-ai-chat" data-configured="<?php echo ! empty( $settings['api_key'] ) ? '1' : '0'; ?>">
	<section class="mms-ai-chat__panel" id="mms-ai-chat-panel" role="dialog" aria-modal="false" aria-labelledby="mms-ai-chat-title" hidden>
		<header class="mms-ai-chat__header">
			<div class="mms-ai-chat__identity">
				<span class="mms-ai-chat__avatar" aria-hidden="true">
					<svg viewBox="0 0 24 24" focusable="false"><path d="M12 2l1.7 5.3L19 9l-5.3 1.7L12 16l-1.7-5.3L5 9l5.3-1.7L12 2zm6 13l.9 2.6L22 19l-3.1 1.1L18 23l-.9-2.9L14 19l3.1-1.4L18 15z" /></svg>
				</span>
				<div>
					<h2 id="mms-ai-chat-title"><?php esc_html_e( 'MMS Assistant', 'mms-membership' ); ?></h2>
					<p><?php esc_html_e( 'Membership FAQ guide', 'mms-membership' ); ?></p>
				</div>
			</div>
			<div class="mms-ai-chat__header-actions">
				<button type="button" class="mms-ai-chat__text-button" data-mms-ai-clear><?php esc_html_e( 'Clear', 'mms-membership' ); ?></button>
				<button type="button" class="mms-ai-chat__icon-button" data-mms-ai-close aria-label="<?php esc_attr_e( 'Close chat', 'mms-membership' ); ?>">
					<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" /></svg>
				</button>
			</div>
		</header>

		<div class="mms-ai-chat__body">
			<div class="mms-ai-chat__messages" id="mms-ai-chat-messages" role="log" aria-live="polite" aria-relevant="additions text">
				<div class="mms-ai-chat__message mms-ai-chat__message--assistant" data-mms-ai-welcome>
					<div class="mms-ai-chat__bubble"><?php echo esc_html( $settings['welcome_message'] ); ?></div>
				</div>
				<div class="mms-ai-chat__quick" data-mms-ai-quick>
					<?php foreach ( $prompts as $prompt ) : ?>
						<button type="button" class="mms-ai-chat__quick-button" data-mms-ai-prompt="<?php echo esc_attr( $prompt ); ?>"><?php echo esc_html( $prompt ); ?></button>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="mms-ai-chat__typing" data-mms-ai-typing role="status" hidden>
				<span class="mms-ai-chat__typing-dots" aria-hidden="true"><i></i><i></i><i></i></span>
				<span><?php esc_html_e( 'MMS Assistant is typing…', 'mms-membership' ); ?></span>
			</div>

			<div class="mms-ai-chat__error" data-mms-ai-error role="alert" hidden>
				<p data-mms-ai-error-text></p>
				<div>
					<button type="button" class="mms-ai-chat__retry" data-mms-ai-retry><?php esc_html_e( 'Retry', 'mms-membership' ); ?></button>
					<button type="button" class="mms-ai-chat__dismiss" data-mms-ai-dismiss aria-label="<?php esc_attr_e( 'Dismiss error', 'mms-membership' ); ?>">&times;</button>
				</div>
			</div>
		</div>

		<footer class="mms-ai-chat__footer">
			<form class="mms-ai-chat__form" data-mms-ai-form>
				<label class="mms-ai-chat__sr-only" for="mms-ai-chat-input"><?php esc_html_e( 'Your question', 'mms-membership' ); ?></label>
				<div class="mms-ai-chat__honeypot" aria-hidden="true">
					<label for="mms-ai-chat-website"><?php esc_html_e( 'Leave this field empty', 'mms-membership' ); ?></label>
					<input type="text" id="mms-ai-chat-website" name="mms_ai_website" tabindex="-1" autocomplete="off" />
				</div>
				<textarea id="mms-ai-chat-input" name="message" rows="1" maxlength="<?php echo esc_attr( (int) $settings['max_message_length'] ); ?>" placeholder="<?php esc_attr_e( 'Type your question…', 'mms-membership' ); ?>" required></textarea>
				<button type="submit" class="mms-ai-chat__send" aria-label="<?php esc_attr_e( 'Send message', 'mms-membership' ); ?>" disabled>
					<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 4l16 8-16 8 3-8-3-8zm3 8h13" /></svg>
				</button>
			</form>
			<div class="mms-ai-chat__meta">
				<span data-mms-ai-count>0 / <?php echo esc_html( (int) $settings['max_message_length'] ); ?></span>
				<span><?php esc_html_e( 'FAQ answers only. AI can make mistakes.', 'mms-membership' ); ?></span>
			</div>
			<p class="mms-ai-chat__privacy"><?php esc_html_e( 'Do not share passwords, ID numbers, email addresses or payment details. Messages are processed by Groq; MMS does not store chat transcripts.', 'mms-membership' ); ?></p>
		</footer>
	</section>

	<button type="button" class="mms-ai-chat__launcher" data-mms-ai-open aria-expanded="false" aria-controls="mms-ai-chat-panel" aria-label="<?php esc_attr_e( 'Ask MMS', 'mms-membership' ); ?>">
		<span class="mms-ai-chat__launcher-icon" aria-hidden="true">
			<svg viewBox="0 0 24 24" focusable="false"><path d="M4 4h16v12H8l-4 4V4zm2 4v2h12V8H6zm0 4v2h8v-2H6z" /></svg>
		</span>
		<span class="mms-ai-chat__launcher-label"><?php esc_html_e( 'Ask MMS', 'mms-membership' ); ?></span>
		<span class="mms-ai-chat__launcher-dot" aria-hidden="true"></span>
	</button>

	<noscript>
		<p class="mms-ai-chat__noscript"><?php esc_html_e( 'AI Chat requires JavaScript. Please contact MACM for membership assistance.', 'mms-membership' ); ?></p>
	</noscript>
</div>
