<dialog id="profileDialog" aria-labelledby="profileTitle">
<form id="profileEdit" method="dialog" autocomplete="off">
    <header><h2 id="profileTitle">填寫勞報資料</h2><button type="button" id="profileClose" aria-label="關閉">✕</button></header>
    <div class="profileFields">
        <p>以下皆為必填。選擇銀行轉帳時，請一併填寫帳戶。</p>
        <label>姓名<input name="name" maxlength="100"></label>
        <label>聯絡電話<input name="phone" type="tel" maxlength="50"></label>
        <label>身分證字號<input name="identity_number" maxlength="30"></label>
        <label>國籍<select name="nationality">
            <option value="">請選擇</option><option value="domestic">本國人</option>
            <option value="foreign_183">外國人（在臺滿 183 天）</option>
            <option value="foreign_under_183">外國人（在臺未滿 183 天）</option>
        </select></label>
        <label class="wide">戶籍地址<input name="registered_address" maxlength="500"></label>
        <label class="wide">通訊地址<input name="mailing_address" maxlength="500"></label>
        <label>支領方式<select name="payment_method">
            <option value="">請選擇</option><option value="bank">銀行轉帳</option><option value="cash">現金</option>
        </select></label>
        <label hidden>帳戶<input name="account" maxlength="500"></label>
        <p>請上傳清晰的 JPEG 或 PNG，每面最多 5 MiB。選取後立即上傳，系統會自動加蓋專用章。</p>
        @foreach(['front'=>'正面','back'=>'反面'] as $side=>$label)
        <div data-side="{{ $side }}" class="face">
            <strong>身分證{{ $label }}</strong>
            <img alt="身分證{{ $label }}" hidden>
            <span role="status">尚未上傳</span>
            @foreach(['拍照','選擇檔案'] as $choice)
            <label>{{ $choice }}<input type="file" accept="image/jpeg,image/png" @if($loop->first) capture="environment" @endif aria-label="{{ $label }}{{ $choice }}"></label>
            @endforeach
        </div>
        @endforeach
    </div>
    <footer><p id="profileError" role="alert"></p><button type="submit">儲存勞報資料</button></footer>
</form>
</dialog>
