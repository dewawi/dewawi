from pathlib import Path
import subprocess, tempfile, time, shutil
import signal

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)
root=Path(__file__).parent
work=Path(tempfile.mkdtemp(prefix='dewawi-suppression-db-'))
server=None
try:
 r=subprocess.run(['mariadb-install-db','--no-defaults','--datadir='+str(work/'data'),'--tmpdir='+str(work),'--auth-root-authentication-method=normal','--skip-test-db'],stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
 if r.returncode: raise RuntimeError(r.stdout)
 socket=str(work/'mysql.sock')
 server=subprocess.Popen(['mariadbd','--no-defaults','--datadir='+str(work/'data'),'--socket='+socket,'--skip-networking','--tmpdir='+str(work),'--pid-file='+str(work/'server.pid'),'--log-error='+str(work/'server.log'),'--innodb-buffer-pool-size=32M','--innodb-log-file-size=8M'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 for _ in range(100):
  if server.poll() is not None: raise RuntimeError((work/'server.log').read_text())
  if Path(socket).exists() and subprocess.run(['mariadb-admin','--no-defaults','--socket='+socket,'--user=root','ping'],capture_output=True).returncode==0: break
  time.sleep(.1)
 else:
  raise RuntimeError('Isolated MariaDB not ready: '+(work/'server.log').read_text())
 runtime=work/'runtime'
 (runtime/'library/PHPMailer').mkdir(parents=True)
 shutil.copyfile(root/'fixtures/suppression-mailer.php', runtime/'library/PHPMailer/PHPMailer.php')
 for name in ['SMTP.php','Exception.php']: (runtime/'library/PHPMailer'/name).write_text('<?php // Test transport only.\n')
 historical=subprocess.check_output(['git','show','9a4be649:install/config/update-1.1.7-1.1.8.sql'], cwd=root.parent.parent)
 (runtime/'legacy-email-block.sql').write_bytes(b'-- BEGIN durable email suppression'+historical.split(b'-- BEGIN durable email suppression',1)[1])
 (runtime/'structure-1.1.7.sql').write_bytes(subprocess.check_output(['git','show','1.1.7:install/config/structure.sql'], cwd=root.parent.parent))
 result=subprocess.run(['php','-d','mysqli.default_socket='+socket,str(root/'email-suppression.php'),socket,str(runtime)],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
 print(result.stdout)
 if result.returncode: raise SystemExit(result.returncode)
 result=subprocess.run(['python3',str(root/'email-suppression-ui.py'),str(runtime)],text=True)
 raise SystemExit(result.returncode)
finally:
 if server is not None:
  server.terminate()
  server.wait(timeout=20)
 shutil.rmtree(work)
