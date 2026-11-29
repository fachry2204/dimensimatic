using System.Diagnostics;

namespace Dimensimatic.Desktop;

internal static class ChildProcessShutdown
{
    public static void Stop(IEnumerable<int> children, int? protectedInstallerId)
    {
        foreach (var id in children)
        {
            // The update installer must outlive the desktop host that launched it.
            if (id == protectedInstallerId) continue;
            try
            {
                using var child = Process.GetProcessById(id);
                if (!child.HasExited) child.Kill(entireProcessTree: true);
                child.WaitForExit(5_000);
            }
            catch (ArgumentException) { }
            catch (InvalidOperationException) { }
            catch (System.ComponentModel.Win32Exception) { }
        }
    }
}
