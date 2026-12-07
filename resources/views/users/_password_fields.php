<div class="form-field">
    <label for="password"><?= h($passwordLabel) ?></label>
    <div class="um-password-wrap">
        <input class="form-input" id="password" name="password" type="password" required
               autocomplete="new-password" maxlength="64" data-password-input>
        <button class="button button-secondary" type="button" data-password-toggle aria-controls="password password_confirmation" aria-pressed="false">Mostrar</button>
    </div>
    <div class="um-strength" data-password-strength data-level="empty">
        <span class="um-strength-bar"><span></span></span>
        <small data-password-strength-label>Digite a senha</small>
    </div>
    <span class="field-help">De 6 a 12 caracteres, sem espaço no início ou no fim. A senha nunca é exibida depois de salva.</span>
</div>
<div class="form-field">
    <label for="password_confirmation">Confirmar senha</label>
    <input class="form-input" id="password_confirmation" name="password_confirmation" type="password" required
           autocomplete="new-password" maxlength="64" data-password-confirm>
    <span class="field-help" data-password-match aria-live="polite"></span>
</div>
