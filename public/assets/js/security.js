// Account → Security: draws the authenticator QR code from the setup link (qrcode-generator, MIT).
document.querySelectorAll('[data-qr]').forEach(function (box) {
    if (typeof qrcode !== 'function') {
        return;
    }
    var qr = qrcode(0, 'M');
    qr.addData(box.getAttribute('data-qr'));
    qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 4, scalable: true });
});
