using System.Diagnostics;
using System.Net.Http.Headers;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using Microsoft.Win32;

internal static class Program
{
    private const string CredTarget = "NewDoc.Helper.Token";
    private static readonly HttpClient Http = new() { Timeout = TimeSpan.FromMinutes(2) };

    private static async Task<int> Main(string[] args)
    {
        try
        {
            if (args.Length > 0 && args[0].StartsWith("newdoc://", StringComparison.OrdinalIgnoreCase))
            {
                return await OpenFromUrlAsync(args[0]);
            }
            if (args.Length > 0 && args[0].Equals("--logout", StringComparison.OrdinalIgnoreCase))
            {
                await LogoutAsync();
                return 0;
            }
            RegisterProtocol();
            await LoginInteractiveAsync();
            return 0;
        }
        catch (Exception ex)
        {
            ShowMessage("NewDOC Helper", "Falha: " + ex.Message);
            return 1;
        }
    }

    private static string BaseUrl()
    {
        var path = Path.Combine(AppContext.BaseDirectory, "helper.config.json");
        if (!File.Exists(path))
        {
            throw new InvalidOperationException("helper.config.json não encontrado ao lado do executável.");
        }
        using var doc = JsonDocument.Parse(File.ReadAllText(path));
        if (!doc.RootElement.TryGetProperty("BaseUrl", out var element))
        {
            throw new InvalidOperationException("BaseUrl ausente em helper.config.json.");
        }
        var url = (element.GetString() ?? "").TrimEnd('/');
        if (url.Length == 0)
        {
            throw new InvalidOperationException("BaseUrl vazio em helper.config.json.");
        }
        return url;
    }

    private static async Task LoginInteractiveAsync()
    {
        Console.Write("E-mail: ");
        var email = (Console.ReadLine() ?? "").Trim();
        Console.Write("Senha: ");
        var password = ReadPassword();
        var body = JsonSerializer.Serialize(new { email, password, device = Environment.MachineName });
        using var content = new StringContent(body, Encoding.UTF8, "application/json");
        var response = await Http.PostAsync(BaseUrl() + "/api/helper/login", content);
        var text = await response.Content.ReadAsStringAsync();
        if (!response.IsSuccessStatusCode)
        {
            throw new InvalidOperationException("Não foi possível autenticar. " + ExtractError(text));
        }
        using var doc = JsonDocument.Parse(text);
        var token = doc.RootElement.GetProperty("token").GetString();
        if (string.IsNullOrWhiteSpace(token))
        {
            throw new InvalidOperationException("Resposta de login sem token.");
        }
        WriteToken(token!, Environment.UserName);
        ShowMessage("NewDOC Helper", "Autenticado com sucesso.\nUse o botão \"Abrir no aplicativo\" no navegador para Excel e Word.");
    }

    private static async Task LogoutAsync()
    {
        var token = ReadToken();
        if (token is null)
        {
            ShowMessage("NewDOC Helper", "Não há sessão salva.");
            return;
        }
        using var request = new HttpRequestMessage(HttpMethod.Post, BaseUrl() + "/api/helper/logout");
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        await Http.SendAsync(request);
        DeleteToken();
        ShowMessage("NewDOC Helper", "Sessão encerrada neste computador.");
    }

    private static async Task<int> OpenFromUrlAsync(string url)
    {
        var match = Regex.Match(url, @"^newdoc://open/(\d+)", RegexOptions.IgnoreCase);
        if (!match.Success)
        {
            ShowMessage("NewDOC Helper", "Link inválido.");
            return 1;
        }
        var id = match.Groups[1].Value;
        var token = ReadToken();
        if (token is null)
        {
            await LoginInteractiveAsync();
            token = ReadToken();
        }
        var response = await GetDocumentAsync(id, token!);
        if (response.StatusCode == System.Net.HttpStatusCode.Unauthorized)
        {
            DeleteToken();
            await LoginInteractiveAsync();
            token = ReadToken();
            response = await GetDocumentAsync(id, token!);
        }
        if (!response.IsSuccessStatusCode)
        {
            var text = await response.Content.ReadAsStringAsync();
            ShowMessage("NewDOC Helper", "Não foi possível abrir o arquivo.\n" + ExtractError(text));
            return 1;
        }
        var rawName = response.Content.Headers.ContentDisposition?.FileNameStar
            ?? response.Content.Headers.ContentDisposition?.FileName
            ?? ("documento-" + id);
        var target = Path.Combine(Path.GetTempPath(), "NewDOC", SanitizeFileName(rawName));
        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        await using (var stream = File.Create(target))
        {
            await response.Content.CopyToAsync(stream);
        }
        Process.Start(new ProcessStartInfo(target) { UseShellExecute = true });
        return 0;
    }

    private static async Task<HttpResponseMessage> GetDocumentAsync(string id, string token)
    {
        using var request = new HttpRequestMessage(HttpMethod.Get, BaseUrl() + "/api/helper/documents/" + id);
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        return await Http.SendAsync(request, HttpCompletionOption.ResponseHeadersRead);
    }

    private static string SanitizeFileName(string raw)
    {
        var name = raw.Trim('"');
        foreach (var invalid in Path.GetInvalidFileNameChars())
        {
            name = name.Replace(invalid, '_');
        }
        return string.IsNullOrWhiteSpace(name) ? "documento" : name;
    }

    private static string ExtractError(string json)
    {
        try
        {
            using var doc = JsonDocument.Parse(json);
            return doc.RootElement.TryGetProperty("error", out var error) ? error.GetString() ?? "erro" : "erro";
        }
        catch
        {
            return "erro";
        }
    }

    private static string ReadPassword()
    {
        var builder = new StringBuilder();
        ConsoleKeyInfo key;
        while ((key = Console.ReadKey(true)).Key != ConsoleKey.Enter)
        {
            if (key.Key == ConsoleKey.Backspace)
            {
                if (builder.Length > 0) builder.Length--;
            }
            else if (!char.IsControl(key.KeyChar))
            {
                builder.Append(key.KeyChar);
            }
        }
        Console.WriteLine();
        return builder.ToString();
    }

    private static void RegisterProtocol()
    {
        using var classes = Registry.CurrentUser.CreateSubKey(@"Software\Classes\newdoc");
        classes.SetValue(null, "URL:NewDOC Helper");
        classes.SetValue("URL Protocol", "");
        using var command = classes.CreateSubKey(@"shell\open\command");
        var exe = Environment.ProcessPath ?? Path.Combine(AppContext.BaseDirectory, "NewDoc.Helper.exe");
        command.SetValue(null, "\"" + exe + "\" \"%1\"");
    }

    [DllImport("user32.dll", CharSet = CharSet.Unicode)]
    private static extern int MessageBoxW(IntPtr hWnd, string text, string caption, uint type);

    private static void ShowMessage(string caption, string text) => MessageBoxW(IntPtr.Zero, text, caption, 0x40);

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct Credential
    {
        public uint Flags;
        public uint Type;
        public string TargetName;
        public string Comment;
        public System.Runtime.InteropServices.ComTypes.FILETIME LastWritten;
        public uint CredentialBlobSize;
        public IntPtr CredentialBlob;
        public uint Persist;
        public uint AttributeCount;
        public IntPtr Attributes;
        public string TargetAlias;
        public string UserName;
    }

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool CredWriteW(ref Credential credential, uint flags);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool CredReadW(string target, uint type, uint flags, out IntPtr credential);

    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern void CredFree(IntPtr buffer);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool CredDeleteW(string target, uint type, uint flags);

    private static void WriteToken(string secret, string userName)
    {
        var bytes = Encoding.UTF8.GetBytes(secret);
        var blob = Marshal.AllocHGlobal(bytes.Length);
        try
        {
            Marshal.Copy(bytes, 0, blob, bytes.Length);
            var credential = new Credential
            {
                Type = 1,
                TargetName = CredTarget,
                CredentialBlob = blob,
                CredentialBlobSize = (uint) bytes.Length,
                Persist = 2,
                UserName = userName,
            };
            if (!CredWriteW(ref credential, 0))
            {
                throw new InvalidOperationException("Não foi possível gravar a credencial (erro " + Marshal.GetLastWin32Error() + ").");
            }
        }
        finally
        {
            Marshal.FreeHGlobal(blob);
        }
    }

    private static string? ReadToken()
    {
        if (!CredReadW(CredTarget, 1, 0, out var pointer))
        {
            return null;
        }
        try
        {
            var credential = Marshal.PtrToStructure<Credential>(pointer);
            if (credential.CredentialBlobSize == 0)
            {
                return null;
            }
            var bytes = new byte[credential.CredentialBlobSize];
            Marshal.Copy(credential.CredentialBlob, bytes, 0, bytes.Length);
            return Encoding.UTF8.GetString(bytes);
        }
        finally
        {
            CredFree(pointer);
        }
    }

    private static void DeleteToken() => CredDeleteW(CredTarget, 1, 0);
}
