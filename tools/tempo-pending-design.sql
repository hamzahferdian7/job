-- Jalankan sekali sebelum rilis. Biaya sementara tidak menjadi piutang sebelum cutting terukur.
ALTER TABLE JobDetails ADD COLUMN pending_design_fee INT UNSIGNED NULL;
DELIMITER //
CREATE TRIGGER tempo_preserve_design BEFORE UPDATE ON JobDetails FOR EACH ROW
BEGIN
    DECLARE cutting DECIMAL(15,2);
    DECLARE fee BIGINT;
    -- Nota lain tidak melewati logika pemulihan. Perubahan status tidak menghapus biaya.
    IF OLD.pending_design_fee IS NOT NULL THEN
        SET fee = OLD.pending_design_fee;
        IF COALESCE(NEW.total_price,0) = 0 THEN
            IF NOT (NEW.pending_design_fee <=> fee) OR COALESCE(NEW.is_paid,0) <> 0
               OR COALESCE(NEW.dp_amount,0) <> 0 OR COALESCE(NEW.extra_charges,'') NOT IN ('','[]') THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Desain tersimpan. Pulihkan cutting sebelum mengubah tagihan.';
            END IF;
        ELSE
            -- Terima total cutting saja atau total gabungan. Tolak rincian yang ambigu.
            SET cutting = JSON_UNQUOTE(JSON_EXTRACT(NEW.ukuran_items,'$.items[0].total'));
            IF cutting IS NULL OR cutting <= 0 OR cutting <> ROUND(cutting)
               OR JSON_LENGTH(NEW.ukuran_items,'$.items') <> 1
               OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(NEW.ukuran_items,'$.source')),'') <> 'helmi_titanium'
               OR COALESCE(JSON_EXTRACT(NEW.ukuran_items,'$.items[0].line_length_cm') + 0,0) <= 0
               OR NEW.total_price NOT IN (cutting,cutting+fee)
               OR COALESCE(NEW.diskon,0) <> 0 OR COALESCE(NEW.is_paid,0) <> 0 OR COALESCE(NEW.dp_amount,0) <> 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Periksa rincian cutting Helmi. Desain sementara tetap tersimpan.';
            END IF;
            IF COALESCE(NEW.extra_charges,'') NOT IN ('','[]') AND
               (JSON_LENGTH(NEW.extra_charges) <> 1 OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(NEW.extra_charges,'$[0].name')),'') <> 'Biaya Desain'
               OR COALESCE(JSON_EXTRACT(NEW.extra_charges,'$[0].amount') + 0,0) <> fee) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Biaya tambahan berbeda dari desain yang sudah disimpan.';
            END IF;
            SET NEW.total_price = cutting + fee;
            SET NEW.extra_charges = JSON_ARRAY(JSON_OBJECT('name','Biaya Desain','amount',fee,
                'included',1,'note','Helmi Titanium','previous_total',0,'recovered_design',1));
            SET NEW.pending_design_fee = NULL;
        END IF;
    ELSEIF OLD.extra_charges LIKE '%"recovered_design"%' AND JSON_VALID(OLD.extra_charges) THEN
        -- Impor berulang tidak boleh mengganti total gabungan dengan cutting saja.
        IF JSON_EXTRACT(OLD.extra_charges,'$[0].recovered_design') = 1
           AND (NOT (OLD.extra_charges <=> NEW.extra_charges) OR NOT (OLD.total_price <=> NEW.total_price)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Nota hasil pemulihan sudah mencakup biaya desain.';
        END IF;
    END IF;
END//
DELIMITER ;
