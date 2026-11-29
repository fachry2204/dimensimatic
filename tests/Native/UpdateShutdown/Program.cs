using System.Diagnostics;
using System.Reflection;
using Dimensimatic.Desktop;

if (args.Contains("--child")) { Thread.Sleep(30_000); return 0; }

Process StartTestChild()
{
    var info = new ProcessStartInfo(Environment.ProcessPath!) { UseShellExecute = false, CreateNoWindow = true };
    info.ArgumentList.Add(Assembly.GetExecutingAssembly().Location);
    info.ArgumentList.Add("--child");
    return Process.Start(info) ?? throw new InvalidOperationException("Cannot start test child");
}

using var installer = StartTestChild();
using var worker = StartTestChild();
try
{
    ChildProcessShutdown.Stop([worker.Id, installer.Id], installer.Id);
    if (!worker.WaitForExit(5000)) throw new Exception("Worker survived shutdown");
    if (installer.HasExited) throw new Exception("Installer was killed with workers");
    ChildProcessShutdown.Stop([installer.Id], null);
    if (!installer.WaitForExit(5000)) throw new Exception("Normal shutdown failed to stop its child");
    Console.WriteLine("PASS: workers stop, protected installer survives, normal shutdown stops remaining children.");
    return 0;
}
finally
{
    if (!installer.HasExited) installer.Kill(true);
    if (!worker.HasExited) worker.Kill(true);
}
