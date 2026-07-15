const http = require('http');

// Health check for nginx port 3003 (job dashboard)
function check() {
    http.get('http://127.0.0.1:3003/', (res) => {
        if (res.statusCode !== 200) {
            console.error('nginx port 3003 DOWN, status:', res.statusCode);
            process.exit(1);
        }
        res.resume();
    }).on('error', (e) => {
        console.error('nginx port 3003 DOWN:', e.message);
        process.exit(1);
    });
}

setInterval(check, 30000);
check();
console.log('dashboard-bcm health monitor started (nginx :3003)');
