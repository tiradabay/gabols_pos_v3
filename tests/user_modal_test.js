// Isolated interaction harness for the shipped modal script; no browser or live data.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Element {
    constructor(tag, attributes = {}, children = []) {
        this.tag = tag; this.attributes = attributes; this.children = children;
        this.dataset = {}; this.listeners = {}; this.value = attributes.value || '';
        this.defaultValue = this.value; this.disabled = false; this.open = false;
        this.textContent = ''; this.hidden = false;
    }
    matches(selector) {
        if (selector === 'input:not([type="hidden"]):not(:disabled)') return this.tag === 'input' && this.attributes.type !== 'hidden' && !this.disabled;
        const match = selector.match(/^([a-z]+)?(?:\[([^=\]]+)(?:="([^"]*)")?\])?$/);
        return !!match && (!match[1] || this.tag === match[1]) && (!match[2] || (match[2] in this.attributes && (match[3] === undefined || this.attributes[match[2]] === match[3])));
    }
    querySelectorAll(selector) {
        return this.children.flatMap((child) => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    addEventListener(type, callback) { (this.listeners[type] ||= []).push(callback); }
    dispatch(type, properties = {}) { (this.listeners[type] || []).forEach((callback) => callback({target: this, ...properties})); }
    focus() { focused = this; }
    showModal() { this.open = true; }
    close() { this.open = false; this.dispatch('close'); }
    reset() { this.querySelectorAll('input').concat(this.querySelectorAll('select')).forEach((field) => { field.value = field.defaultValue; }); }
    getBoundingClientRect() { return {left: 10, top: 10, right: 500, bottom: 600}; }
}
const field = (name, value = '', type = 'text') => new Element('input', {name, value, type});
const close = () => new Element('button', {'data-close-user-dialog': ''});
const alert = () => new Element('div', {role: 'alert'});
const makeForm = (fields) => {
    const form = new Element('form', {}, fields);
    form.elements = {namedItem: (name) => fields.find((item) => item.attributes.name === name)};
    return form;
};
const addForm = makeForm([field('user_id','0','hidden'), field('full_name'), field('username'), field('role_id'), field('password','','password')]);
const lockedRole = new Element('input',{type:'text',value:'Admin',readonly:'','data-locked-admin-field':''});
const lockedStatus = new Element('input',{type:'text',value:'Active',readonly:'','data-locked-admin-field':''});
const editForm = makeForm([field('user_id','2','hidden'), field('full_name','Invalid draft'), field('username'), new Element('select',{name:'role_id'}), new Element('select',{name:'is_active'}),lockedRole,lockedStatus]);
const resetForm = makeForm([field('user_id','2','hidden'), field('current_password','','password'), field('password','','password')]);
const recoveryInput = field('recovery_email','saved@example.invalid','email');
const recovery = new Element('label',{},[recoveryInput]);
recovery.dataset = {administratorId:'1',emailValue:'saved@example.invalid'};
editForm.children.push(recovery);
const deleteForm = makeForm([field('user_id','2','hidden'), field('current_password','','password'), new Element('button',{type:'submit'})]);
const name = new Element('strong', {'data-delete-user-name':''});
const add = new Element('dialog', {}, [addForm,close(),alert()]);
const edit = new Element('dialog', {}, [editForm,resetForm,close(),alert()]);
const remove = new Element('dialog', {}, [deleteForm,name,close(),alert()]);
const opener = new Element('button', {'data-open-user-dialog':''});
const row = (id, fullName, roleId, active) => {
    const editor = new Element('button', {'data-edit-user':''});
    const deleter = new Element('button', {'data-delete-user':''});
    editor.dataset = {userId:id, fullName, username:'user.'+id, roleId, isActive:active};
    deleter.dataset = {userId:id, fullName};
    return {editor, deleter};
};
const first = row('27','User <b>One</b>','42','0');
const second = row('28','User Two','96','1');
const self = row('1','Current Admin','1','1'); self.deleter.disabled = true;
self.editor.dataset.adminLocked = 'true';
const root = new Element('main',{},[add,edit,remove,opener,first.editor,first.deleter,second.editor,second.deleter,self.editor,self.deleter]);
const ids = {'add-user-dialog':add,'edit-user-dialog':edit,'delete-user-dialog':remove,'edit-user-form':editForm,'administrator-recovery-email':recovery};
const document = {getElementById:(id)=>ids[id], querySelector:(selector)=>root.querySelector(selector), querySelectorAll:(selector)=>root.querySelectorAll(selector)};
let focused;
edit.dataset.openOnLoad = 'true';
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname,'../public/assets/js/admin-user-modal.js'),'utf8'), {document});
let checks = 0;
const verify = (condition, label) => { assert.ok(condition,label); checks++; };
verify(edit.open && focused === editForm.elements.namedItem('full_name'),'Server validation reopens and focuses Edit without discarding draft');
verify(editForm.elements.namedItem('full_name').value === 'Invalid draft','Failed submitted values preserved initially');
edit.close();
opener.dispatch('click');
verify(add.open && !edit.open,'Add opens independently');
addForm.elements.namedItem('username').value = 'draft.create';
addForm.elements.namedItem('password').value = 'temporary secret';
add.querySelector('[data-close-user-dialog]').dispatch('click');
verify(!add.open && addForm.elements.namedItem('password').value === '', 'Cancel closes and clears password');
first.editor.dispatch('click');
verify(edit.open && !add.open,'Row Edit opens shared dialog');
verify(recovery.hidden && recoveryInput.disabled,'Non-admin edit hides and disables recovery email');
verify(editForm.elements.namedItem('full_name').value === 'User <b>One</b>','Name populated as field value');
verify(editForm.elements.namedItem('role_id').value === '42' && editForm.elements.namedItem('is_active').value === '0','Dynamic role and status loaded');
verify(editForm.elements.namedItem('user_id').value === '27' && resetForm.elements.namedItem('user_id').value === '27','Save and password reset target same selected user');
verify(addForm.elements.namedItem('user_id').value === '0' && addForm.elements.namedItem('username').value === 'draft.create','Edit leaves Add form untouched');
resetForm.elements.namedItem('current_password').value = 'temporary secret';
edit.close(); second.editor.dispatch('click');
verify(resetForm.elements.namedItem('current_password').value === '', 'Switching users clears password');
verify(editForm.elements.namedItem('user_id').value === '28' && resetForm.elements.namedItem('user_id').value === '28' && editForm.elements.namedItem('role_id').value === '96','Second user replaces all targets and role');
edit.dispatch('click',{clientX:20,clientY:20});
verify(edit.open,'Dialog padding click does not dismiss unsaved form');
edit.dispatch('click',{clientX:0,clientY:0});
verify(!edit.open,'Backdrop dismisses modal');
self.editor.dispatch('click');
verify(!recovery.hidden && !recoveryInput.disabled,'Protected Administrator edit shows enabled recovery email');
verify(recoveryInput.value==='saved@example.invalid','Saved email populates the existing Edit form');
verify(editForm.querySelector('[name="recovery_email"]')===recoveryInput,'Recovery email belongs to Save changes form');
recoveryInput.value='unsaved@example.invalid';
edit.close();
self.editor.dispatch('click');
verify(editForm.elements.namedItem('role_id').hidden && editForm.elements.namedItem('is_active').hidden,'Administrator dropdowns hidden on row click');
verify(recoveryInput.value==='saved@example.invalid','Reopening Edit restores the saved email instead of an unsaved draft');
verify(!lockedRole.hidden && !lockedStatus.hidden && lockedRole.value === 'Admin' && lockedStatus.value === 'Active','Administrator sees locked Admin and Active fields');
verify(editForm.elements.namedItem('role_id').value === '1' && editForm.elements.namedItem('is_active').value === '1','Original administrator access values submitted');
edit.close(); first.editor.dispatch('click');
verify(!editForm.elements.namedItem('role_id').hidden && !editForm.elements.namedItem('is_active').hidden && lockedRole.hidden && lockedStatus.hidden,'Switching from admin restores non-admin dropdowns');
verify(recovery.hidden && recoveryInput.disabled,'Switching from admin disables email submission');
edit.close();
first.deleter.dispatch('click');
verify(remove.open && deleteForm.elements.namedItem('user_id').value === '27','Delete opens with correct target');
verify(name.textContent === 'User <b>One</b>' && name.children.length === 0,'Confirmation uses literal name without HTML injection');
deleteForm.elements.namedItem('current_password').value = 'temporary secret';
remove.querySelector('[data-close-user-dialog]').dispatch('click');
verify(!remove.open && deleteForm.elements.namedItem('current_password').value === '', 'Cancel Delete clears password and closes without submission');
self.deleter.dispatch('click');
verify(!remove.open,'Disabled self-delete cannot open dialog');
second.deleter.dispatch('click');
verify(remove.open && name.textContent === 'User Two' && deleteForm.elements.namedItem('user_id').value === '28','Next Delete replaces name and target');
verify(edit.querySelector('[role="alert"]').hidden && remove.querySelector('[role="alert"]').hidden,'Stale errors cleared on new target');
console.log(`PASS: ${checks} Users modal interaction checks (isolated DOM harness).`);
